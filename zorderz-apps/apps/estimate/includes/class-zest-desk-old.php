<?php
/**
 * ZEST_Desk_Old - the Document desk's older documents: estimates and invoices that began in the billing system, opened
 * from the copies this site keeps, and sent again or paid on through the desk's own store.
 *
 *   the site's copies (read only; the billing system is never asked)      the desk
 *   ------------------------------------------------------------------    --------------------------------------------
 *   zest_estimates           Estimates' own rows, lines and all           estimates(), invoices()  the lists
 *   zana_ledger_estimates    the assistant's ledger: status, totals       doc()        one of them, read only
 *   zana_ledger_invoices     the same for invoices                        refusal()    why it can't be sent again or paid on
 *   Commission's copy        whole invoices (ZCC_Invoice_Copy_Bridge)     link()       ONE desk record per document
 *   zch_feed (through ZEST_Book)  an invoice's lines, when no copy has it
 *   zest_client_index        a customer's email address
 *
 * WHO. Estimates' own rule, for every document and every list: the administrator tier and the office (each with "view
 * others' data") see all; anyone else an estimate that one of its rows makes theirs (ZEST_Salesperson::owned_state), never
 * one an administrator removed them from; an invoice made from such an estimate, or one that names their code. The desk's
 * own "sees every document" never applies to these. A list holds exactly what Open opens: the rows that may be a person's
 * are picked in SQL first (a superset), then each is confirmed by the very rule Open uses.
 *
 * WHAT MAY BE SENT AGAIN. An estimate only while it is open: never one deleted, archived, accepted, declined, without
 * prices, out of date (the ledger says another total) or asking a deposit over the limit. An invoice while the site's
 * copies agree about its money and were read within the last day: a customer is never told a balance from an older one, and no
 * payment is recorded against it. What could not be read refuses; it is never taken as "nothing against it".
 *
 * ONE RECORD PER DOCUMENT. The desk's record of an older document has a number worked out from the document's id
 * (linked_number(): never a day's own number), so the store's unique number makes a second one impossible; it is marked
 * done with the billing system's own id before any email or payment, so nothing ever creates it there again.
 *
 * WHAT A CUSTOMER APPROVED is kept as a fingerprint (hashes, no words): an approval counts for Estimates' row, and for the
 * billing system's own copy, only while that copy still holds the very version the customer saw.
 *
 * Log lines carry kinds, document numbers and ids, and counts: never a name, an email, a phone or an address.
 *
 * The parts: ZEST_Desk_Old_Copies (reading the copies and the two lists), ZEST_Desk_Old_Prints (the fingerprints),
 * ZEST_Desk_Old_Record (the desk's record: number, body, link, states), ZEST_Desk_Old_History (estimates made in the billing system
 * itself, from the sealed history; and whether an estimate was invoiced there already).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-zest-desk-old-copies.php';
require_once __DIR__ . '/trait-zest-desk-old-prints.php';
require_once __DIR__ . '/trait-zest-desk-old-record.php';
require_once __DIR__ . '/trait-zest-desk-old-history.php';

final class ZEST_Desk_Old {

	use ZEST_Desk_Old_Copies;
	use ZEST_Desk_Old_Prints;
	use ZEST_Desk_Old_Record;
	use ZEST_Desk_Old_History;

	/* ---- how much one request reads ---- */

	/** The most rows one list carries (the newest), and one search answers; the screen says when there were more. */
	const MAX_ROWS = 800;
	const FIND_MAX = 50;
	/** Estimates made in the billing system itself, listed for those who see all (a summary, never sent again). */
	const BILLING_ONLY_MAX = 300;
	/** The most estimates and invoices one request checks for someone who does not see all (`capped` says so). */
	const EST_SCAN_MAX = 4000;
	const SCAN_MAX     = 1500;
	/** Ids asked of a table in one statement; whole invoices in one (a copy can be large). */
	const CHUNK       = 200;
	const FACTS_CHUNK = 50;
	/** The desk's own records read for the lists' states: pages of 200, at most this many. */
	const STORE_PAGES = 10;

	/* ---- the desk's record of a document ---- */

	/** Another request holding a record's claim is waited for this long, in seconds. */
	const LINK_WAIT_S = 6;
	/** A claim older than this was left by a request that died. */
	const STUCK_S = 900;
	/** linked_number(): 44 month values x 100 day values, 31^4 letter tails, and a prime that shares no factor with either. */
	const SPAN    = 4400;
	const LETTERS = 923521;
	const MULT    = 1000003;

	/** Where an estimate stands, as a number a list can compare. */
	const WORDS = array( 1 => 'draft', 2 => 'sent', 3 => 'viewed', 4 => 'replied', 5 => 'accepted', 6 => 'invoiced' );

	/** What an invoice owes is told to its customer, and paid on, only from a copy read within this many seconds (it is read every hour). */
	const COPY_MAX_AGE_S = 86400;

	/** The version of the fingerprints' rules (seen_print()): one kept by other rules is made again. */
	const PRINT_V = 1;
	/** Options, one per desk record, written once: what its customer approved, and what it came onto the desk with. Hashes only. */
	const SEEN_PREFIX  = 'zest_desk_seen_';
	const PRINT_PREFIX = 'zest_desk_print_';

	/** Tests: seconds in place of microtime( true ), and what a pause does, for link()'s wait. */
	public static $clock = null;
	public static $pause = null;

	/** The classes asked for a list row's words and the invoice list, for Commission's invoice copy, and for test records (tests name their own). */
	public static $book    = 'ZEST_Book';
	public static $bridge  = 'ZCC_Invoice_Copy_Bridge';
	public static $copy    = 'ZCC_Invoice_Copy';
	public static $privacy = 'ZEST_Privacy_View';

	/** Per request: is there any older document on this site? null: not asked yet. */
	private static $any = null;

	/** Per request: may this person see this document? "kind:id:uid" => bool. Only an answer is kept, never a failed read. */
	private static $seen = array();

	/** The last look could not be decided because a copy could not be read (not "it is not there"). */
	private static $read_failed = false;

	/** Why the last doc() answered null, in words, when it was not simply "not found"; else ''. */
	private static $none_words = '';

	/* ================================================================== the words */

	/** The sentences the screens show as they are; '' for a key there is none of. */
	public static function say( string $key ): string {
		switch ( $key ) {
			/* an estimate made in the billing system itself, from the sealed history */
			case 'H_CHANGED':
				return __( 'This estimate changed in the billing system since it was copied, so it can\'t be sent again yet. Try again in about an hour.', 'zorderz' );
			case 'H_NEWEST':
				return __( 'The newest version of this estimate could not be copied, so it can\'t be sent again from here.', 'zorderz' );
			case 'H_UNKNOWN':
				return __( 'This estimate\'s status in the billing system is not known here, so it can\'t be sent again.', 'zorderz' );
			case 'H_REWORDED':
				return __( 'This estimate changed in the billing system since it came onto the desk, so the desk\'s copy of it can\'t be sent again. Make a new estimate instead.', 'zorderz' );
			case 'H_LONG':
				return __( 'A line on this estimate is longer than the desk keeps, so it can\'t be sent again from here. Make a new estimate instead.', 'zorderz' );
			case 'H_TOTALS':
				return __( 'The billing system has tax or a discount on this estimate, and the customer\'s page can\'t show those, so it can\'t be sent again from here. Make a new estimate instead.', 'zorderz' );
			case 'H_CURRENCY':
				return __( 'This estimate is not in the business\'s own currency, so it can\'t be sent again from here.', 'zorderz' );
			case 'H_NUMBER':
				return __( 'The customer\'s page can\'t show this estimate\'s number as it is in the billing system, so it can\'t be sent again from here. Make a new estimate instead.', 'zorderz' );
			case 'H_BELOW':
				return __( 'The credits on this estimate bring its total to nothing or less, so it can\'t be sent again. Make a new estimate instead.', 'zorderz' );
			case 'H_ZERO':
				return __( 'This estimate has no prices yet, so it can\'t be sent again. Make a new estimate with prices instead.', 'zorderz' );
			case 'H_UNREAD':
				return __( 'The sealed copy of this estimate could not be read just now. Try again in a moment.', 'zorderz' );
			case 'H_GONE':
				return __( 'This estimate was made in the billing system, and its sealed copy can\'t be opened now, so nothing was sent. If it is still so tomorrow, make a new estimate instead.', 'zorderz' );
			case 'H_WHO':
				return __( 'This estimate was made in the billing system, so only the owner, an administrator or the office can send it. Nothing was sent.', 'zorderz' );
			case 'H_OFF':
				return __( 'This estimate was made in the billing system and is checked against its sealed copy before it is sent. The history of the billing system is not on now, so nothing was sent. Ask an administrator.', 'zorderz' );
			case 'H_FORBIDDEN':
				return __( 'This estimate was made in the billing system, and sending those again is not allowed on this site any more (the desk\'s Admin page). Nothing was sent.', 'zorderz' );
			/* a second invoice of one estimate */
			case 'INVOICED':
				/* translators: %s: an invoice's number */
				return __( 'The billing system already has invoice #%s for this estimate, so nothing was saved. To make a second one all the same, reload the app and save it again.', 'zorderz' );
			case 'INVOICED_ANY':
				return __( 'The billing system already has an invoice for this estimate, so nothing was saved. To make a second one all the same, reload the app and save it again.', 'zorderz' );
			case 'NOT_FOUND':
				return __( 'That document was not found.', 'zorderz' );
			case 'NOT_ALLOWED':
				return __( 'Earlier estimates and invoices are shown to people who use Estimates.', 'zorderz' );
			case 'NO_LINES_EST':
				return __( 'This site has no copy of this estimate\'s lines (it was made in the billing system itself), so it can\'t be sent again from here.', 'zorderz' );
			case 'NO_LINES_INV':
				return __( 'This site has no copy of this invoice\'s lines, so it can\'t be sent again from here yet.', 'zorderz' );
			case 'DELETED_EST':
				return __( 'This estimate was deleted in the billing system, so it can\'t be sent again.', 'zorderz' );
			case 'DELETED_INV':
				return __( 'This invoice was deleted in the billing system, so it can\'t be sent again or paid here.', 'zorderz' );
			case 'ACCEPTED':
				return __( 'This estimate is already accepted. Send its invoice instead.', 'zorderz' );
			case 'ARCHIVED':
				return __( 'This estimate is archived in the billing system, so it is not open and can\'t be sent again.', 'zorderz' );
			case 'DECLINED':
				return __( 'The customer declined this estimate, so it is not open and can\'t be sent again. If they want it after all, reopen it in Estimates first.', 'zorderz' );
			case 'ZERO':
				return __( 'This estimate has no prices yet, so it can\'t be sent again. Make a new estimate from it with prices instead.', 'zorderz' );
			case 'ADJUSTED':
				return __( 'This estimate has a discount, tax or shipping amount apart from its lines, which the desk can\'t show yet, so it can\'t be sent again from here.', 'zorderz' );
			case 'STALE':
				return __( 'The billing system has a newer version of this estimate than this site\'s copy (the totals differ), so it can\'t be sent again from here until the copy has caught up.', 'zorderz' );
			case 'INV_STALE':
				return __( 'This site\'s two saved copies of this invoice disagree about what is paid and owed (one was read more recently), so it can\'t be sent again or paid on here. Ask an administrator.', 'zorderz' );
			case 'UNCHECKED':
				return __( 'This site\'s saved copy could not be read just now, so this can\'t be checked. Nothing was sent or recorded. Try again in a minute.', 'zorderz' );
			case 'CHANGED':
				return __( 'This changed since it came onto the desk (its total, or what is paid and owed), so it can\'t be sent again from here. Ask an administrator.', 'zorderz' );
			case 'CHANGED_PAY':
				return __( 'This invoice changed since it came onto the desk (its total, or what is paid and owed), so no payment can be recorded on it here. Ask an administrator.', 'zorderz' );
			case 'NOTHING_OWED':
				return __( 'Nothing is owed on this invoice, so there is no payment to record.', 'zorderz' );
			case 'NOT_INVOICE':
				return __( 'Payments are recorded on invoices.', 'zorderz' );
			case 'DEPOSIT_UNREAD':
				return __( 'The deposit wording on this estimate could not be checked, so it was not sent. Ask an administrator.', 'zorderz' );
			case 'NO_NUMBER':
				return __( 'This document can\'t be sent again from here (the desk could not give it a number). Ask an administrator.', 'zorderz' );
			case 'MISMATCH':
				return __( 'The desk\'s record of this document does not match it, so nothing was sent. Ask an administrator.', 'zorderz' );
			case 'UNSURE':
				return __( 'The desk may have recorded it. Try again in a moment.', 'zorderz' );
			case 'BUSY':
				return __( 'It is being recorded on the desk right now. Try again in a minute.', 'zorderz' );
			case 'BUSY_OTHER':
				return __( 'Another request is recording it on the desk right now. Try again in a minute; if it still says this, try again in about 15 minutes.', 'zorderz' );
		}
		return '';
	}

	/* ================================================================== who */

	/** Who sees every older document: Estimates' administrator tier and the office, each with "view others' data". */
	public static function admin_tier( int $uid ): bool {
		return class_exists( 'ZEST_Desk' ) && ZEST_Desk::old_sees_all( $uid );
	}

	/**
	 * May this person open older documents here: may they use Estimates (whose data these are; the shared device never), and
	 * has this site a billing system, or copies of the documents of one it had? A site that never had one has no such
	 * documents, and no list of them.
	 */
	public static function allowed( int $uid ): bool {
		if ( ! class_exists( 'ZEST_Desk' ) || ! ZEST_Desk::may_use_estimates( $uid ) || ( class_exists( 'ZEST_Access' ) && ZEST_Access::is_kiosk( $uid ) ) ) {
			return false;
		}
		if ( null === self::$any ) {
			self::$any = ZEST_Desk::billing_connected() || self::has_copies();
		}
		return self::$any;
	}

	/** Could the last look not be decided because a copy could not be read? Then the screen says so, never "not found". */
	public static function read_failed(): bool {
		return self::$read_failed;
	}

	public static function none_words(): string {
		return self::$none_words;
	}

	/** The person's own salesperson code, when it names exactly them (a code two accounts hold names nobody); else ''. */
	private static function own_code( int $uid ): string {
		$c = class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::initials_of( $uid ) : '';
		return '' !== $c && ZEST_Salesperson::person_for_code( $c ) === $uid ? $c : '';
	}

	/** Estimates' "may make estimates" permission: only "0" says no. */
	private static function may_make( int $uid ): bool {
		$can = get_user_meta( $uid, 'zest_can_create_estimate', true );
		return '' === $can || '1' === (string) $can || true === $can;
	}

	/**
	 * Estimates' rule for one estimate, from its rows here: the administrator tier; else never when an administrator
	 * removed this person from any of its rows; else when any of its rows is theirs. No row: nobody else's.
	 */
	private static function est_rule( int $uid, array $rows ): bool {
		if ( self::admin_tier( $uid ) ) {
			return true;
		}
		if ( $uid <= 0 ) {
			return false;
		}
		$mine = false;
		foreach ( $rows as $r ) {
			if ( class_exists( 'ZEST_Access_Requests' ) && ZEST_Access_Requests::is_revoked( $uid, (int) ( $r['id'] ?? 0 ) ) ) {
				return false;
			}
			$mine = $mine || ZEST_Desk::owns_row( $uid, $r );
		}
		return $mine;
	}

	/**
	 * The rule for one invoice ("each salesperson their own"): the administrator tier; else the estimate it was made from
	 * decides when an administrator removed this person from it (never) or it is theirs; else a code the invoice names is
	 * exactly theirs, and they may make estimates.
	 *
	 * @param array|null $rows  the rows of the estimate it came from ([]: none known)
	 * @param string[]   $codes the codes the invoice names
	 */
	private static function inv_rule( int $uid, array $rows, array $codes ): bool {
		if ( self::admin_tier( $uid ) ) {
			return true;
		}
		if ( $uid <= 0 ) {
			return false;
		}
		foreach ( $rows as $r ) {
			if ( class_exists( 'ZEST_Access_Requests' ) && ZEST_Access_Requests::is_revoked( $uid, (int) ( $r['id'] ?? 0 ) ) ) {
				return false;
			}
		}
		if ( $rows && self::est_rule( $uid, $rows ) ) {
			return true;
		}
		$mine = self::own_code( $uid );
		return '' !== $mine && self::may_make( $uid ) && in_array( $mine, $codes, true );
	}

	/** May this person see this older estimate? null: what decides it could not be read just now (never kept as "no"). */
	public static function may_see_estimate( int $uid, string $id ): ?bool {
		if ( $uid <= 0 || ! self::id_ok( 'estimate', $id ) ) {
			return false;
		}
		if ( self::admin_tier( $uid ) ) {
			return true;
		}
		$k = 'estimate:' . $id . ':' . $uid;
		if ( isset( self::$seen[ $k ] ) ) {
			return self::$seen[ $k ];
		}
		$rows = self::rows_of( $id );
		if ( null === $rows ) {
			self::$read_failed = true;
			return null;
		}
		return self::$seen[ $k ] = self::est_rule( $uid, $rows );
	}

	/** May this person see this older invoice? null: what decides it could not be read just now (never kept as "no"). */
	public static function may_see_invoice( int $uid, string $id ): ?bool {
		if ( $uid <= 0 || ! self::id_ok( 'invoice', $id ) ) {
			return false;
		}
		if ( self::admin_tier( $uid ) ) {
			return true;
		}
		$k = 'invoice:' . $id . ':' . $uid;
		if ( isset( self::$seen[ $k ] ) ) {
			return self::$seen[ $k ];
		}
		$facts = self::invoice_facts( array( $id ) );
		$rows  = null === $facts ? null : self::rows_of_many( self::origins( $facts ) );
		if ( null === $facts || null === $rows ) {
			self::$read_failed = true;
			return null;
		}
		$f = $facts[ $id ] ?? null;
		return self::$seen[ $k ] = null !== $f && self::inv_rule( $uid, $rows[ $f['est_id'] ] ?? array(), $f['codes'] );
	}

	/** The same, yes or no: what could not be read is "no" for this look only. */
	public static function may_see( int $uid, string $kind, string $id ): bool {
		return true === ( 'estimate' === $kind ? self::may_see_estimate( $uid, $id ) : ( 'invoice' === $kind ? self::may_see_invoice( $uid, $id ) : false ) );
	}

	/** Forgets what this request read and decided (the tests: a new request). */
	public static function flush(): void {
		self::$seen        = array();
		self::$tables      = array();
		self::$any         = null;
		self::$warranty    = null;
		self::$read_failed = false;
		self::$none_words  = '';
		if ( self::bridge() && is_callable( array( self::$bridge, 'reset' ) ) ) {
			self::bridged( static function () {
				self::$bridge::reset();   // it keeps its own per-request answers
				return array();
			} );
		}
	}

	/* ================================================================== one document */

	/**
	 * One older document this person may open, or null: not there, deleted in the billing system, or not theirs (the same
	 * null, so the screen says the same words); read_failed() tells when it could not be decided. An estimate from
	 * Estimates' own newest row of it, an invoice from the site's copies.
	 *
	 * @return array|null kind, fb_id, number, client_id, customer, email, lines [ { name, description, qty, rate_cents,
	 *   amount_cents } ], notes, terms, reference, issued, due, subtotal_cents, amount_cents, adjust_cents, paid_cents,
	 *   outstanding_cents, status, fb_word, acc_manual, open, declined, unchecked, sent_here, vis_state, zero, stale,
	 *   adjusted, lines_ok, fb_only, as_of, source, estimate_id, sp, row; an invoice also discount_cents, overdue, changed_at
	 *
	 * $history: also an estimate with no row in Estimates at all (made in the billing system itself), from the sealed history. Asked
	 * for only where one is opened and sent again; everybody else gets null for it.
	 */
	public static function doc( int $uid, string $kind, string $id, bool $history = false ): ?array {
		self::$read_failed = false;
		self::$none_words  = '';
		if ( $uid <= 0 || ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || ! self::id_ok( $kind, $id ) || ! class_exists( 'ZEST_Desk' ) ) {
			return null;
		}
		$d = 'estimate' === $kind ? self::open_estimate( $uid, $id, $history ) : self::open_invoice( $uid, $id );
		return null === $d || 1 === (int) $d['vis_state'] ? null : $d;
	}

	private static function open_estimate( int $uid, string $id, bool $history = false ): ?array {
		$rows = self::rows_of( $id );
		if ( null === $rows ) {
			self::$read_failed = true;
			return null;
		}
		if ( ! $rows && $history ) {
			return self::history_doc( $uid, $id );
		}
		if ( ! $rows || ! self::est_rule( $uid, $rows ) ) {
			return null;
		}
		$led = self::ledger_estimates( array( $id ) );
		$dec = self::declined_ids( array( $id ) );
		// a copy that is there and could not be read is never taken as "nothing against it"
		$d          = self::est_doc( $rows[0], is_array( $led ) ? ( $led[ $id ] ?? null ) : null, is_array( $dec ) && isset( $dec[ $id ] ), false === $led || null === $dec );
		$d['as_of'] = self::ledger_as_of( 'estimates' );
		return $d;
	}

	private static function open_invoice( int $uid, string $id ): ?array {
		$facts = self::invoice_facts( array( $id ) );
		$rows  = null === $facts ? null : self::rows_of_many( self::origins( $facts ) );
		if ( null === $facts || null === $rows ) {
			self::$read_failed = true;
			return null;
		}
		$f = $facts[ $id ] ?? null;
		return null !== $f && self::inv_rule( $uid, $rows[ $f['est_id'] ] ?? array(), $f['codes'] ) ? self::inv_doc( $id, $f ) : null;
	}

	/**
	 * Why this document can't be sent again ($purpose 'send') or paid on ('pay') from the desk: { code, message }, or null
	 * when it can.
	 */
	public static function refusal( array $d, string $purpose ): ?array {
		$inv = 'invoice' === $d['kind'];
		$no  = static function ( string $code, string $key ): array {
			return array( 'code' => $code, 'message' => self::say( $key ) );
		};
		if ( 1 === (int) $d['vis_state'] ) {
			return $no( 'deleted', $inv ? 'DELETED_INV' : 'DELETED_EST' );
		}
		if ( 'pay' === $purpose && ! $inv ) {
			return $no( 'not_invoice', 'NOT_INVOICE' );
		}
		if ( ! empty( $d['unchecked'] ) ) {
			return $no( 'unchecked', 'UNCHECKED' );
		}
		if ( $inv && ! empty( $d['stale'] ) ) {
			return $no( 'stale', 'INV_STALE' );   // the two copies disagree about money: neither is trusted
		}
		if ( 'pay' === $purpose && (int) $d['outstanding_cents'] <= 0 ) {
			return $no( 'nothing_owed', 'NOTHING_OWED' );
		}
		if ( 'pay' !== $purpose && ( ! empty( $d['fb_only'] ) || empty( $d['lines_ok'] ) ) ) {
			return $no( 'no_lines', $inv ? 'NO_LINES_INV' : 'NO_LINES_EST' );
		}
		if ( ! $inv ) {
			return self::estimate_refusal( $d, $no );
		}
		$as_of = (string) ( $d['as_of'] ?? '' );
		return self::fresh( $as_of ) ? null : array( 'code' => 'copy_old', 'message' => self::copy_old_words( $as_of ) );
	}

	/**
	 * Why the desk makes no invoice and no PDF of this estimate: what keeps it from being sent again, but for its customer's yes.
	 * An accepted one is what an invoice is made of (a second one is asked about when it is saved).
	 */
	public static function paper_refusal( array $d ): ?array {
		return self::refusal( 'estimate' === $d['kind'] && in_array( $d['status'], array( 'accepted', 'invoiced' ), true ) ? array( 'status' => 'sent', 'open' => true ) + $d : $d, 'send' );
	}

	/** Was a copy read at this time (ISO UTC) read lately enough to say what is owed today? A time not known, or ahead of the clock, is no. */
	public static function fresh( string $as_of ): bool {
		$at = '' !== $as_of ? strtotime( $as_of ) : false;
		return false !== $at && $at >= time() - self::COPY_MAX_AGE_S && $at <= time() + 300;
	}

	/** Why an invoice waits for the site's copy to be read again, with the day the copy is from. */
	private static function copy_old_words( string $as_of ): string {
		$at = '' !== $as_of ? strtotime( $as_of ) : false;
		if ( false === $at || $at > time() ) {
			return __( 'It is not known when this site\'s copy of the billing system was last refreshed, so what is owed on this invoice may have changed since. Nothing was sent or recorded. Ask an administrator to refresh the copy, then try again.', 'zorderz' );
		}
		$form = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'F j, Y' ) : 'F j, Y';
		/* translators: %s: a date */
		return sprintf( __( 'This site\'s copy of the billing system is from %s, so what is owed on this invoice may have changed since. Nothing was sent or recorded. Ask an administrator to refresh the copy, then try again.', 'zorderz' ), function_exists( 'wp_date' ) ? (string) wp_date( $form, $at ) : gmdate( $form, $at ) );
	}

	/** The rest of refusal() for an estimate: only an open one, whole, priced and up to date, is sent again. */
	private static function estimate_refusal( array $d, callable $no ): ?array {
		if ( in_array( $d['status'], array( 'accepted', 'invoiced' ), true ) ) {
			return $no( 'accepted', 'ACCEPTED' );
		}
		if ( ! empty( $d['declined'] ) ) {
			return $no( 'declined', 'DECLINED' );
		}
		if ( 'archived' === $d['status'] || ( empty( $d['open'] ) && ! isset( $d['no'] ) ) ) {
			return $no( 'not_open', 'ARCHIVED' );
		}
		if ( isset( $d['no'] ) ) {
			return $d['no'];   // history_doc()'s own
		}
		if ( ! empty( $d['zero'] ) ) {
			return $no( 'zero', 'history' === $d['source'] ? ( array_filter( array_column( $d['lines'], 'amount_cents' ) ) ? 'H_BELOW' : 'H_ZERO' ) : 'ZERO' );
		}
		if ( ! empty( $d['adjusted'] ) ) {
			return $no( 'adjusted', 'ADJUSTED' );
		}
		if ( ! empty( $d['stale'] ) ) {
			return $no( 'stale', 'STALE' );
		}
		return self::deposit_refusal( $d );
	}

	/**
	 * The deposit limit, exactly as Estimates' own Send asks it (ZEST_Deposit_Check: only what surely asks over the limit
	 * refuses; the limit is the job's own state's), on the estimate as it would go. null when it may go; a check that fails
	 * refuses.
	 */
	public static function deposit_refusal( array $d ): ?array {
		if ( ! class_exists( 'ZEST_Deposit_Check' ) ) {
			return null;
		}
		$money = static function ( int $cents ): array {
			return array( 'amount' => ZEST_Docs_Gate::money( $cents ) );
		};
		$doc = array(
			'estimateid'      => (string) $d['fb_id'],
			'estimate_number' => (string) $d['number'],
			'customer_name'   => (string) ( $d['customer']['name'] ?? '' ),
			'notes'           => (string) $d['notes'],
			'terms'           => (string) $d['terms'],
			'amount'          => $money( (int) $d['amount_cents'] ),
			'lines'           => array(),
		);
		foreach ( $d['lines'] as $l ) {
			$doc['lines'][] = array( 'name' => (string) $l['name'], 'description' => (string) $l['description'], 'qty' => (string) $l['qty'], 'unit_cost' => $money( (int) $l['rate_cents'] ) );
		}
		$row = ( is_array( $d['row'] ?? null ) ? $d['row'] : array() ) + array( 'id' => 0, 'billing_doc_num' => (string) $d['number'], 'customer_state' => (string) ( $d['customer']['state'] ?? '' ) );
		try {
			return ZEST_Deposit_Check::refusal( $row, $doc, 'sent' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: the deposit wording of billing estimate ' . (string) $d['fb_id'] . ' could not be checked (' . get_class( $e ) . '); it was not sent again.' );
			return array( 'code' => 'deposit_unread', 'message' => self::say( 'DEPOSIT_UNREAD' ) );
		}
	}

	/* ================================================================== small things */

	/** Is this the shape of the billing system's id for that kind? An invoice's is a whole number: the copies keep no other. */
	private static function id_ok( string $kind, string $id ): bool {
		return 'invoice' === $kind ? 1 === preg_match( '/^[1-9]\d{0,17}\z/', $id ) : ZEST_Desk::fb_id_ok( $id );
	}

	/** The ids of a list that are ids of that kind, each once, as text. */
	private static function ids( string $kind, array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id = is_scalar( $id ) ? (string) $id : '';
			if ( self::id_ok( $kind, $id ) ) {
				$out[ 'k' . $id ] = $id;
			}
		}
		return array_values( $out );
	}

	/** An amount of the billing system's ({ amount } or a plain number) in whole minor units. */
	private static function minor( $v ): int {
		$v = is_array( $v ) ? ( $v['amount'] ?? 0 ) : $v;
		return is_numeric( $v ) ? (int) round( (float) $v * 100 ) : 0;
	}

	private static function date( $v ): string {
		$v = substr( trim( is_scalar( $v ) ? (string) $v : '' ), 0, 10 );
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $v ) && '0000-00-00' !== $v ? $v : '';
	}

	/** A stored UTC time (MySQL text or unix seconds) as ISO 8601 UTC, or ''. */
	private static function utc( $v ): string {
		if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) && strlen( $v ) >= 9 ) ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', (int) $v );
		}
		$v = trim( is_scalar( $v ) ? (string) $v : '' );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $v ) || 0 === strpos( $v, '0000' ) ) {
			return '';
		}
		$t = strtotime( str_replace( 'T', ' ', substr( $v, 0, 19 ) ) . ' UTC' );
		return $t ? gmdate( 'Y-m-d\TH:i:s\Z', $t ) : '';
	}

	private static function clip( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? (string) mb_substr( $s, 0, $n ) : substr( $s, 0, $n );
	}
}
