<?php
/**
 * ZCC_FreshBooks — invoice source for the commission engine.
 *
 * A thin adapter over the theme's ZDZ_Core_FreshBooks client, which owns the
 * provider's address and the sign-in. This class does only the
 * commission-relevant work: fetch a window, normalise each invoice, harvest the
 * attribution codes from the free-text reference, extract discount / card-fee
 * ledger rows, and apply the PAYABILITY GATE.
 *
 * SAFETY FLOOR (ZDZ_Compensation::payability()): the provider's own status
 * filter is never trusted, so status is re-checked after the fetch. A string
 * status (v3_status/status) is authoritative; the integer code is never
 * hand-mapped; money is the last-resort fallback.
 *
 * WHERE IT READS: the billing system, live, always. The one exception is a scope a
 * caller opens itself, with_source( 'copy', fn ): inside it the same windows are read
 * from the invoice copy (ZCC_Invoice_Copy) and pass the same gates. Only the count verb
 * and its checks open one; no pay path, month lock, REST route or screen does.
 *
 * AN ANSWER WITHOUT A LIST of invoices is a read that failed, on every road (list_in()).
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-reading.php';    // the business's words
require_once __DIR__ . '/class-zcc-coverage.php';   // how far back a period is read

class ZCC_FreshBooks {

	/** Invoices per page asked of the billing system, and the most pages one window may take. */
	const PER_PAGE  = 100;
	/** So many days after a period an invoice can be dated that was paid in it: paid today, dated for the day of the work. */
	const AHEAD_DAYS = 31;
	const MAX_PAGES = 200;

	/** So many invoices are read one by one for one period (get_paid_late()), and so many seconds that may take. */
	const LATE_MAX = 60;
	const LATE_S   = 30.0;
	/** Where there are more, the invoices made in so many days before the look-back are read as a list first. */
	const LATE_LIST_DAYS = 365;

	/** Request-scoped memo so several verbs in one turn share ONE fetch. */
	private static $memo = [];

	/** What a live read of a window met beside what it kept: { ids: every invoice in it, parts: those with money on them that are not payable }. */
	private static $met = [];

	/** Why the last fetch failed ('' when it did not): a reason code, never invoice text. */
	private static $last_error = '';

	/** Set only inside with_source( 'copy', … ): where windows are read, and the memo of that scope. */
	private static $source    = '';
	private static $reader    = null;
	private static $copy_memo = [];

	/** The answers the counters were given since begin_recording(), and the raw invoices behind each; null: not recording. */
	private static $recorder = null;
	private static $raw_memo = [];

	/** Set only inside with_deadline(): when a live read must stop (microtime), and how many it stopped. */
	private static $deadline       = null;
	private static $deadline_cap   = null;
	private static $deadline_stops = 0;

	/** With less than this many seconds left a page is not asked for, and no request waits less. */
	const DEADLINE_MIN_S = 5;

	/**
	 * Tests install a stand-in here: an object with get_invoices( array $params ) answering the
	 * billing system's list shape. Production leaves it null and uses ZDZ_Core_FreshBooks.
	 *
	 * @var object|null
	 */
	public static $client = null;

	private static function client() {
		if ( is_object( self::$client ) ) {
			return self::$client;
		}
		return class_exists( 'ZDZ_Core_FreshBooks' ) ? new ZDZ_Core_FreshBooks() : null;
	}

	/** Is a FreshBooks connection configured? */
	public static function is_connected(): bool {
		if ( is_object( self::$client ) ) {
			return true;
		}
		if ( ! class_exists( 'ZDZ_Core_FreshBooks' ) ) {
			return false;
		}
		try {
			$c = new ZDZ_Core_FreshBooks();
			return method_exists( $c, 'is_configured' ) ? (bool) $c->is_configured() : true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The reason code of the last failed fetch in this request, '' when none failed. */
	public static function last_error(): string {
		return self::$last_error;
	}

	/** Is there somewhere to read invoices from in this scope: the copy, or a connected billing system? */
	public static function can_read(): bool {
		return 'copy' === self::$source || self::is_connected();
	}

	/**
	 * Fetch + normalise paid/payable invoices in a date window.
	 *
	 * A payment-basis window ('paid') asks the billing system for invoices ISSUED from
	 * lookback days before the window to AHEAD_DAYS after it (some are paid before the day they
	 * are dated), then keeps those collected inside it. An invoice paid later than the lookback
	 * after it was issued is not among them: commission and pay by the piece ask for it too (get_paid_late()), a count
	 * does not, and the Coverage tab measures how many there are. Every page is read; deleted invoices are left
	 * out. A failed read returns [] and sets last_error(), so a caller can say "couldn't be
	 * loaded" instead of showing $0.
	 *
	 * @param string $date_start YYYY-MM-DD
	 * @param string $date_end   YYYY-MM-DD
	 * @param array|string|null $status Allowed statuses (default from Compensation).
	 * @param string $date_basis 'paid' (period tracks collection) | 'issued'.
	 * @return array Normalised invoices (already gated to payable).
	 */
	public static function get_invoices( string $date_start, string $date_end, $status = null, string $date_basis = 'paid' ): array {
		$gate     = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::payability() : [ 'statuses' => [ 'paid', 'partial' ], 'money_tolerance' => 0.005 ];
		$statuses = is_array( $status ) ? array_map( 'strtolower', $status ) : ( is_string( $status ) && $status !== '' ? array_map( 'strtolower', explode( ',', $status ) ) : (array) $gate['statuses'] );

		list( $issued_from, $issued_to ) = 'paid' === $date_basis ? self::issued_window( $date_start, $date_end ) : [ $date_start, $date_end ];

		$key = $date_start . '|' . $date_end . '|' . $date_basis . '|' . implode( ',', $statuses );
		return self::read_window( $key, $issued_from, $issued_to, static function ( array $raw, array $inv ) use ( $date_start, $date_end, $date_basis, $statuses, $gate ) {
			// PAYABILITY GATE — re-check after the fetch; never trust the filter.
			if ( ! self::is_payable_status( $raw, $inv, $statuses, (float) $gate['money_tolerance'] ) ) {
				return false;
			}
			if ( 'paid' === $date_basis || 'issued' === $date_basis ) {
				$day = self::day_of( $inv, $date_basis );
				return '' === $day || ( $day >= $date_start && $day <= $date_end );
			}
			return true;
		} );
	}

	/** The days on which the invoices were made that are read for payments from $start to $end. @return string[] first, last */
	private static function issued_window( string $start, string $end ): array {
		$from = strtotime( $start . ' 00:00:00 UTC' );
		$to   = strtotime( $end . ' 00:00:00 UTC' );
		return [ false === $from ? $start : gmdate( 'Y-m-d', $from - ZCC_Coverage::lookback_days() * 86400 ), false === $to ? $end : gmdate( 'Y-m-d', $to + self::AHEAD_DAYS * 86400 ) ];
	}

	/** What the live read behind get_invoices( $start, $end ) met: { ids, parts }, or null when it was not read here. */
	private static function met( string $start, string $end ): ?array {
		$gate = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::payability() : [ 'statuses' => [ 'paid', 'partial' ] ];
		return 'copy' === self::$source ? null : ( self::$met[ $start . '|' . $end . '|paid|' . implode( ',', (array) $gate['statuses'] ) ] ?? null );
	}

	/**
	 * The invoices that were paid off in these days, and made too long before them for get_invoices() to find. The PAYMENTS of
	 * the days name them, and each is read for itself: what "changed since" would not do, because the billing system does not
	 * always move that day when money comes in. A payment of another day in the answer means that the days were not obeyed: a
	 * read that failed, not a list.
	 *
	 * For what somebody is paid, after get_invoices() for the same days, and live only.
	 *
	 * @return array{0:array,1:string} the invoices, normalised; and how it went: 'read', 'failed' (just now), 'refused' (the
	 *                                 billing system does not let this site read payments), or '' (nothing to ask with)
	 */
	public static function get_paid_late( string $start, string $end ): array {
		$met    = self::met( $start, $end );
		$client = null === $met ? null : self::client();
		if ( ! $client || ! method_exists( $client, 'list_page' ) ) {
			return [ [], '' ];
		}
		$key = 'late|' . $start . '|' . $end;
		if ( ! isset( self::$memo[ $key ] ) ) {
			try {
				self::$memo[ $key ] = [ self::read_paid_late( $client, $start, $end, $met['ids'] ), 'read' ];
			} catch ( \Throwable $e ) {
				$no = (bool) preg_match( '/\(HTTP 40[134]\)/', $e->getMessage() );   // it answered for the invoices a moment ago
				error_log( 'ZCC_FreshBooks: invoices paid long after they were made could not be read (' . ( $no ? 'refused' : 'failed' ) . ')' );
				self::$memo[ $key ] = [ [], $no ? 'refused' : 'failed' ];
			}
		}
		return self::$memo[ $key ];
	}

	private static function read_paid_late( $client, string $start, string $end, array $have ): array {
		$ids  = [];
		$page = 1;
		do {
			$r = $client->list_page( 'payments', [ 'date_min' => $start, 'date_max' => $end ], $page, 20 );
			foreach ( $r['items'] as $p ) {
				$day = substr( (string) ( $p['date'] ?? '' ), 0, 10 );
				if ( $day < $start || $day > $end ) {
					throw new \RuntimeException( 'other_days' );
				}
				$id = (int) ( $p['invoiceid'] ?? 0 );
				if ( $id > 0 && 1 !== (int) ( $p['vis_state'] ?? 0 ) && ! isset( $have[ $id ] ) ) {
					$ids[ $id ] = true;
				}
			}
			$page++;
		} while ( $page <= $r['pages'] && $page <= self::MAX_PAGES );
		if ( $page <= $r['pages'] ) {
			throw new \RuntimeException( 'too_many_pages' );
		}

		$gate = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::payability() : [ 'statuses' => [ 'paid', 'partial' ], 'money_tolerance' => 0.005 ];
		$out  = [];
		$keep = static function ( array $raw ) use ( &$out, $gate, $start, $end ): void {
			$inv = self::normalize_invoice( $raw );
			$day = self::day_of( $inv, 'paid' );
			if ( $day >= $start && $day <= $end && self::is_payable_status( $raw, $inv, (array) $gate['statuses'], (float) $gate['money_tolerance'] ) ) {
				$out[] = $inv;
			}
		};
		if ( count( $ids ) > self::LATE_MAX ) {   // customers who pay after three months are the rule here
			$from = (int) strtotime( self::issued_window( $start, $end )[0] . ' 00:00:00 UTC' );
			foreach ( self::fetch_raw( gmdate( 'Y-m-d', $from - self::LATE_LIST_DAYS * 86400 ), gmdate( 'Y-m-d', $from - 86400 ) ) as $raw ) {
				$id = (int) ( $raw['invoiceid'] ?? $raw['id'] ?? 0 );
				if ( isset( $ids[ $id ] ) ) {
					unset( $ids[ $id ] );
					$keep( $raw );
				}
			}
			if ( count( $ids ) > self::LATE_MAX ) {
				throw new \RuntimeException( 'too_many_invoices' );
			}
		}
		$until = microtime( true ) + self::LATE_S;
		foreach ( array_keys( $ids ) as $id ) {
			if ( microtime( true ) > $until ) {
				throw new \RuntimeException( 'out_of_time' );
			}
			$raw = self::find_invoice_by_id( $id );
			if ( $raw ) {
				$keep( $raw );
			}
		}
		return $out;
	}

	/**
	 * Invoices with money on them that are not payable, for the days get_invoices() was just asked for: half paid and past its
	 * day, an invoice is "overdue" to the billing system and no longer "partly paid". They earn nothing before they are paid
	 * off; a statement lists them, so that nobody wonders where they went.
	 */
	public static function get_parts_past_due( string $start, string $end ): array {
		return self::met( $start, $end )['parts'] ?? [];
	}

	/**
	 * The day a normalised invoice counts on: 'issued', its invoice date; 'paid', the day it was paid, or its invoice date
	 * when the billing system gives no paid date (part-paid, often). '' when it has neither: then it is in every window.
	 */
	public static function day_of( array $inv, string $date_basis ): string {
		$paid = 'paid' === $date_basis ? substr( (string) ( $inv['date_paid'] ?? '' ), 0, 10 ) : '';
		return '' !== $paid ? $paid : substr( trim( (string) ( $inv['date_completed'] ?? '' ) ), 0, 10 );
	}

	/**
	 * What was SOLD in a window: every invoice dated in it, whatever has been paid on it. Drafts and deleted invoices are
	 * left out, and the date is checked here rather than trusted from the billing system's filter. Same shape, failure and
	 * source rules as get_invoices().
	 */
	public static function get_sold_invoices( string $date_start, string $date_end ): array {
		return self::read_window( $date_start . '|' . $date_end . '|issued|sold', $date_start, $date_end, static function ( array $raw, array $inv ) use ( $date_start, $date_end ) {
			$day = self::day_of( $inv, 'issued' );
			return ! self::is_draft_invoice( $raw ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) && $day >= $date_start && $day <= $date_end;
		} );
	}

	/**
	 * A draft: made, never sent. Its text status says "draft", or its numeric one is 1, which also covers an invoice whose
	 * text status only says it was created.
	 */
	public static function is_draft_invoice( array $raw ): bool {
		foreach ( [ 'v3_status', 'display_status' ] as $k ) {
			$s = strtolower( trim( is_scalar( $raw[ $k ] ?? null ) ? (string) $raw[ $k ] : '' ) );
			if ( '' !== $s && ! ctype_digit( $s ) ) {
				if ( 'draft' === $s ) {
					return true;
				}
				break;
			}
		}
		$n = $raw['status'] ?? null;
		return is_scalar( $n ) && '1' === trim( (string) $n );
	}

	/**
	 * One window, read once a request and normalised: the invoices $keep( raw, normalised ) lets through. [] with
	 * last_error() set when it could not be read.
	 */
	private static function read_window( string $key, string $issued_from, string $issued_to, callable $keep ): array {
		self::$last_error = '';
		if ( ! self::can_read() ) {
			self::$last_error = 'not_connected';
			return [];
		}
		$copy = 'copy' === self::$source;
		$hit  = $copy ? ( self::$copy_memo[ $key ] ?? null ) : ( self::$memo[ 'inv|' . $key ] ?? null );
		if ( is_array( $hit ) ) {
			self::note_read( $key, self::$raw_memo[ self::$source . '|' . $key ] ?? null );
			return $hit;
		}

		try {
			$raw_list = $copy ? self::copy_window( $issued_from, $issued_to ) : self::fetch_raw( $issued_from, $issued_to );
		} catch ( \Throwable $e ) {
			self::$last_error = $copy ? 'copy_failed' : 'fetch_failed';
			error_log( 'ZCC_FreshBooks: invoice fetch failed (' . self::$last_error . ')' );
			return [];
		}

		$out  = [];
		$raws = [];
		$met  = [ 'ids' => [], 'parts' => [] ];
		foreach ( $raw_list as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$inv = self::normalize_invoice( $raw );

			$met['ids'][ $inv['invoice_id'] ] = true;
			if ( ! $keep( $raw, $inv ) ) {
				if ( $inv['outstanding'] > 0.005 && $inv['outstanding'] < $inv['total_amount'] - 0.005 && ! self::is_draft_invoice( $raw ) ) {
					$met['parts'][] = $inv;
				}
				continue;
			}
			$out[] = $inv;
			if ( is_array( self::$recorder ) ) {
				$raws[] = $raw;
			}
		}
		if ( $copy ) {
			self::$copy_memo[ $key ] = $out;
		} else {
			self::$memo[ 'inv|' . $key ] = $out;
			self::$met[ $key ]           = $met;
		}
		if ( is_array( self::$recorder ) ) {
			self::$raw_memo[ self::$source . '|' . $key ] = $raws;
			self::note_read( $key, $raws );
		}
		return $out;
	}

	/** fetch_raw()'s answer, from the invoice copy: the same window of the same list, deleted ones left out. */
	private static function copy_window( string $issued_from, string $issued_to ): array {
		$rows = call_user_func( self::$reader, $issued_from, $issued_to, null );
		if ( ! is_array( $rows ) ) {
			throw new \RuntimeException( 'copy_unreadable' );
		}
		return array_values( array_filter( $rows, static function ( $inv ) {
			return is_array( $inv ) && 1 !== (int) ( $inv['vis_state'] ?? 0 );
		} ) );
	}

	/**
	 * Run $fn with every window read from $source: 'copy' (ZCC_Invoice_Copy::series(), or $reader( from, to, null )) or
	 * 'live' (the billing system, as everywhere else). Put back afterwards, also when $fn throws; scopes nest. The copy
	 * has a memo of its own, so nothing read from it can reach a live caller.
	 *
	 * @return mixed whatever $fn returns
	 */
	public static function with_source( string $source, callable $fn, ?callable $reader = null ) {
		if ( ! in_array( $source, [ 'copy', 'live' ], true ) ) {
			throw new \InvalidArgumentException( 'Unknown invoice source.' );
		}
		if ( 'copy' === $source && null === $reader ) {
			if ( ! class_exists( 'ZCC_Invoice_Copy' ) ) {
				throw new \RuntimeException( 'The invoice copy is not loaded.' );
			}
			$reader = [ 'ZCC_Invoice_Copy', 'series' ];
		}
		$prev = [ self::$source, self::$reader, self::$copy_memo ];
		self::$source    = 'copy' === $source ? 'copy' : '';
		self::$reader    = 'copy' === $source ? $reader : null;
		self::$copy_memo = [];
		try {
			return $fn();
		} finally {
			list( self::$source, self::$reader, self::$copy_memo ) = $prev;
		}
	}

	/** Start noting the invoices behind every answer the counters are given. Returns what to hand end_recording(). */
	public static function begin_recording(): ?array {
		$prev = self::$recorder;
		self::$recorder = [];
		return $prev;
	}

	/** Stop, and return what was noted: rows of { key: "start|end|basis|statuses", invoices: raw invoices }. */
	public static function end_recording( ?array $prev ): array {
		$got = is_array( self::$recorder ) ? self::$recorder : [];
		self::$recorder = $prev;
		if ( null === $prev ) {
			self::$raw_memo = [];
		}
		return $got;
	}

	private static function note_read( string $key, ?array $raws ): void {
		if ( is_array( self::$recorder ) && is_array( $raws ) ) {
			self::$recorder[] = [ 'key' => $key, 'invoices' => $raws ];
		}
	}

	/**
	 * Run $fn with every LIVE read inside it held to $seconds from now: with under DEADLINE_MIN_S left the next page is
	 * not asked for and the read fails (nothing half-read is counted), and no request waits longer than the time left.
	 * Only the background re-check of a count uses it. Put back afterwards; a nested call keeps the earlier limit.
	 *
	 * @return mixed whatever $fn returns
	 */
	public static function with_deadline( float $seconds, callable $fn ) {
		$prev  = self::$deadline;
		$mine  = microtime( true ) + max( 0.0, $seconds );
		$added = null === $prev && null === self::$deadline_cap;
		self::$deadline = null !== $prev && $prev < $mine ? $prev : $mine;
		if ( $added ) {
			self::$deadline_cap = static function ( $args, $url = '' ) {
				return null === self::$deadline ? $args : self::shorter_wait( $args, $url, max( (float) self::DEADLINE_MIN_S, self::$deadline - microtime( true ) ) );
			};
			add_filter( 'http_request_args', self::$deadline_cap, 99, 2 );
		}
		try {
			return $fn();
		} finally {
			self::$deadline = $prev;
			if ( $added ) {
				if ( function_exists( 'remove_filter' ) ) {
					remove_filter( 'http_request_args', self::$deadline_cap, 99 );
				}
				self::$deadline_cap = null;
			}
		}
	}

	/**
	 * One request's arguments with a wait of at most $seconds; a shorter one stays. The sign-in's own request is left as
	 * it is: a key that renews the sign-in works once, so a renewal cut short could sign every app out.
	 */
	public static function shorter_wait( $args, $url, float $seconds ) {
		if ( is_array( $args ) && ! preg_match( '#/(?:oauth2?|token)(?:[/?]|$)#i', is_string( $url ) ? $url : '' ) ) {
			$args['timeout'] = min( (float) ( $args['timeout'] ?? $seconds ), $seconds );
		}
		return $args;
	}

	/** How many reads with_deadline() has stopped for time in this request. */
	public static function deadline_stops(): int {
		return self::$deadline_stops;
	}

	/**
	 * Every invoice issued in a window, page by page, with its lines; deleted ones left out, and
	 * each invoice once (one can move to the next page while the pages are read).
	 * Accepts the billing system's envelope (response.result.invoices) or a client that has
	 * already unwrapped it to a list (list_in()). Throws when a page cannot be read, holds no list, is empty while the
	 * billing system has named more pages after it, or leaves open whether the list goes on.
	 *
	 * @return array[] Raw invoices.
	 */
	public static function fetch_raw( string $issued_from, string $issued_to ): array {
		$client = self::client();
		if ( ! $client || ! method_exists( $client, 'get_invoices' ) ) {
			throw new \RuntimeException( 'no_client' );
		}
		$out   = [];
		$seen  = [];
		$page  = 1;
		$pages = 1;
		do {
			if ( null !== self::$deadline && self::$deadline - microtime( true ) < self::DEADLINE_MIN_S ) {
				self::$deadline_stops++;
				throw new \RuntimeException( 'out_of_time' );
			}
			$resp = $client->get_invoices( [
				'search[date_min]' => $issued_from,
				'search[date_max]' => $issued_to,
				'include[]'        => 'lines',
				'per_page'         => self::PER_PAGE,
				'page'             => $page,
			] );
			list( $list, $said, $named ) = self::list_in( $resp );
			$pages = max( $pages, $said );   // a later page that names fewer, or none, does not make the list shorter
			if ( ( ! $list && $page < $pages ) || ( ! $named && ( count( $list ) >= self::PER_PAGE || ( ! $list && $page > 1 ) ) ) ) {
				throw new \RuntimeException( 'page_missing' );   // an empty page with more to come is a list cut short, not its end
			}
			foreach ( $list as $inv ) {
				$id = (int) ( $inv['invoiceid'] ?? $inv['id'] ?? 0 );
				if ( 1 === (int) ( $inv['vis_state'] ?? 0 ) || isset( $seen[ $id ] ) ) {
					continue;
				}
				if ( $id > 0 ) {
					$seen[ $id ] = true;
				}
				$out[] = $inv;
			}
			$page++;
		} while ( $page <= $pages && $page <= self::MAX_PAGES );
		if ( $page <= $pages ) {
			throw new \RuntimeException( 'too_many_pages' );   // the newest part of a period is not the period
		}
		return $out;
	}

	/**
	 * The invoices in one answer of the billing system, and how many pages there are. An answer that holds no list of
	 * invoices is a read that FAILED, never "there are none": nothing at all, an error, a maintenance page sent as a good
	 * answer, an empty body, a message in some other shape. Then it throws. An empty list, in its place, is a real "none".
	 *
	 * @param mixed $resp The envelope (response.result.invoices), or what a client that unwraps it hands on: { invoices },
	 *                    or the bare invoices. A bare answer with nothing in it is not a list of anything.
	 * @return array{0:array[],1:int,2:bool} the invoices, the number of pages, and whether the answer names it
	 */
	public static function list_in( $resp ): array {
		$list  = null;
		$pages = 1;
		$named = true;   // a list without its envelope is all there is
		if ( is_array( $resp ) && empty( $resp['response']['errors'] ) ) {
			$in = $resp['response']['result'] ?? $resp;
			if ( is_array( $in ) && array_key_exists( 'invoices', $in ) ) {
				$list  = $in['invoices'];
				$pages = max( 1, (int) ( $in['pages'] ?? 1 ) );
				$named = is_numeric( $in['pages'] ?? null );
			} elseif ( $resp && $in === $resp && self::is_list( $resp, true ) ) {
				$list = $resp;
			}
		}
		if ( ! self::is_list( $list ) ) {
			throw new \RuntimeException( 'page_unreadable' );
		}
		return [ $list, $pages, $named ];
	}

	/** Entries numbered from 0, each an object ($with_ids: with an invoice's id); an empty list is a list. */
	private static function is_list( $list, bool $with_ids = false ): bool {
		if ( ! is_array( $list ) || array_keys( $list ) !== array_keys( array_keys( $list ) ) ) {
			return false;
		}
		foreach ( $list as $inv ) {
			if ( ! is_array( $inv ) || ( $with_ids && ! isset( $inv['invoiceid'] ) && ! isset( $inv['id'] ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One page of the invoice list with its lines, for the invoice copy's walk through the history. Strict: throws when
	 * the billing system does not answer, or answers without a list (never read as an empty, finished page).
	 *
	 * @param array $search date_min, date_max (Y-m-d, the issue date), vis_state (2 archived, 1 deleted; absent = the main list)
	 * @return array { invoices: array[], pages: int, total: int }
	 */
	public static function list_invoices_page( array $search, int $page = 1, int $timeout = 20 ): array {
		$client = self::client();
		if ( ! $client || ! method_exists( $client, 'list_page' ) ) {
			throw new \RuntimeException( 'no_client' );
		}
		$r = $client->list_page( 'invoices', $search, $page, $timeout );
		if ( ! self::is_list( $r['items'] ?? null ) ) {
			throw new \RuntimeException( 'page_unreadable' );
		}
		return [ 'invoices' => $r['items'], 'pages' => max( 1, (int) ( $r['pages'] ?? 1 ) ), 'total' => (int) ( $r['total'] ?? 0 ) ];
	}

	/** Drop the request memo (between tests / after a token change). */
	public static function flush_memo(): void {
		self::$memo       = [];
		self::$met        = [];
		self::$copy_memo  = [];
		self::$raw_memo   = [];
		self::$last_error = '';
	}

	/**
	 * Is this billing-system ITEM name the job's location marker? The names (ZCC_Reading:
	 * "location", "loc", and the business's own) are compared whole, whatever their case,
	 * with an optional trailing colon.
	 */
	public static function is_location_item( string $name ): bool {
		$name = strtolower( trim( rtrim( trim( $name ), ':' ) ) );
		if ( '' === $name ) {
			return false;
		}
		foreach ( ZCC_Reading::location_items() as $w ) {
			if ( strtolower( trim( (string) $w ) ) === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalise a raw provider invoice into the shape the calc engine expects.
	 * Reads several possible date keys (issue date is `create_date`, not `date`).
	 *
	 * A line whose billing ITEM is the location marker is the job's location, whatever its
	 * words: a $0 one becomes the invoice's `location` (never a product line); a priced one
	 * stays, marked `is_location`, so it is billed with no cost and a person is asked to look.
	 * No link to the billing system is built: an invoice opens inside the app.
	 */
	public static function normalize_invoice( array $raw ): array {
		$lines     = [];
		$locations = [];
		foreach ( (array) ( $raw['lines'] ?? [] ) as $ln ) {
			if ( ! is_array( $ln ) ) {
				continue;
			}
			$amount = (float) ( $ln['amount']['amount'] ?? $ln['amount'] ?? 0 );
			$name   = trim( (string) ( $ln['name'] ?? '' ) );
			$sub    = trim( (string) ( $ln['description'] ?? '' ) );
			$is_loc = self::is_location_item( $name );
			if ( $is_loc && abs( $amount ) <= 0.005 ) {
				$locations[] = $sub;
				continue;
			}
			$row = [
				'description' => $name . ( '' !== $sub ? ' ' . $sub : '' ),
				'desc_head'   => $name,
				'desc_sub'    => $sub,
				'item_name'   => $name,
				'qty'         => self::quantity( $ln['qty'] ?? null ),
				'unit_cost'   => (float) ( $ln['unit_cost']['amount'] ?? $ln['unit_cost'] ?? 0 ),
				'amount'      => $amount,
			];
			if ( $is_loc ) {
				$row['is_location'] = true;
			}
			$lines[] = $row;
		}

		$issue = (string) ( $raw['create_date'] ?? $raw['generation_date'] ?? $raw['date'] ?? '' );
		$paid  = (string) ( $raw['date_paid'] ?? '' );
		$ref   = (string) ( $raw['po_number'] ?? $raw['reference'] ?? '' );
		$notes = (string) ( $raw['notes'] ?? '' );
		$text  = $ref . ' ' . $notes . ' ' . implode( ' ', $locations ) . ' ' . implode( ' ', array_column( $lines, 'description' ) );

		return [
			'invoice_id'      => (int) ( $raw['id'] ?? $raw['invoiceid'] ?? 0 ),
			'invoice_number'  => (string) ( $raw['invoice_number'] ?? '' ),
			'customer_name'   => trim( (string) ( $raw['organization'] ?? '' ) ) ?: trim( ( $raw['fname'] ?? '' ) . ' ' . ( $raw['lname'] ?? '' ) ),   // a customer without a company has an empty one
			'date_completed'  => $issue,
			'date_paid'       => $paid,
			'location'        => trim( implode( ' ', $locations ) ),
			'postcode'        => self::postcode( $locations, $lines, (string) ( $raw['code'] ?? '' ) ),
			'reference'       => $ref,
			'estimate_number' => (string) ( $raw['estimate_number'] ?? '' ),
			'lines'           => $lines,
			'salesperson_codes' => self::harvest_codes( $text ),
			'codes_in_capitals' => self::harvest_codes( $text, true ),
			'codes_together'  => self::codes_together( $text ),
			'initials_only'   => self::initials_in( $text ),
			'discount_amount' => round( abs( (float) ( $raw['discount_total']['amount'] ?? $raw['discount_amount'] ?? 0 ) ), 2 ),   // the billing system says money off as an amount below zero
			'cc_fee'          => 0.0, // resolved from a line by the calc engine's ledger-kind pass
			'outstanding'     => (float) ( $raw['outstanding']['amount'] ?? $raw['outstanding'] ?? 0 ),
			'total_amount'    => (float) ( $raw['amount']['amount'] ?? $raw['total_amount'] ?? 0 ),
			'v3_status'       => (string) ( $raw['v3_status'] ?? '' ),
			'status'          => (string) ( $raw['status'] ?? '' ),
		];
	}

	/**
	 * The postal code of the job, as the business's country writes one: from the lines that say where it is, then from the ones
	 * at no price, which describe it, then the customer's own. '' when none is said.
	 */
	private static function postcode( array $locations, array $lines, string $own ): string {
		if ( ! class_exists( 'ZDZ_Postcode' ) || ! ZDZ_Postcode::used() ) {
			return '';
		}
		foreach ( $locations as $text ) {
			if ( preg_match_all( '/(?<![\pL\pN#$.\/-])' . ZDZ_Postcode::shape() . '(?![\pL\pN\/"\'%-])/u', $text, $m ) ) {
				return ZDZ_Postcode::kept( end( $m[0] ) );   // an address ends with it, and a house number stands before
			}
		}
		foreach ( $lines as $l ) {
			foreach ( abs( $l['amount'] ) <= 0.005 ? preg_split( '/\R/u', $l['description'] ) ?: [] : [] as $text ) {
				$code = ZDZ_Postcode::at_end( $text )[0];
				if ( '' !== $code ) {
					return ZDZ_Postcode::kept( $code );
				}
			}
		}
		return ZDZ_Postcode::kept( $own );
	}

	/**
	 * A line's quantity as billed: 2.5 stays 2.5, 0 stays 0, a returned piece stays -1; a line that states none is 1.
	 *
	 * @return int|float
	 */
	private static function quantity( $qty ) {
		if ( ! is_numeric( $qty ) ) {
			return 1;
		}
		$n = round( (float) $qty, 6 );
		return floor( $n ) === $n && abs( $n ) < 1e9 ? (int) $n : $n;
	}

	/* ==================================================================
	 * ONE INVOICE, FOR THE IN-APP VIEW (read live, stored nowhere)
	 * ================================================================== */

	/** The start of the connected account's addresses, or '' when no account is connected. */
	private static function account_path(): string {
		$client = self::client();
		$acct   = is_object( $client ) && method_exists( $client, 'account' ) ? (string) $client->account() : '';
		$acct   = '' !== $acct ? $acct : ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_fb_account_id' ) ? (string) ZDZ_Core_Settings::get_fb_account_id() : '' );
		return '' === $acct ? '' : '/accounting/account/' . rawurlencode( $acct );
	}

	/** The connected client and the start of its account's addresses. Throws when nothing can be asked. */
	private static function account_reader(): array {
		$client = self::client();
		$path   = self::account_path();
		if ( ! $client || ! method_exists( $client, 'api_request' ) || '' === $path ) {
			throw new \RuntimeException( 'not_connected' );
		}
		return [ $client, $path ];
	}

	/**
	 * One raw invoice with its lines by its id. Null when it was deleted, or the billing system says there is no such
	 * invoice; throws when it cannot be read.
	 */
	public static function find_invoice_by_id( int $invoice_id ): ?array {
		if ( $invoice_id <= 0 ) {
			return null;
		}
		list( $client, $path ) = self::account_reader();
		$inv = self::invoice_in( $client->api_request( 'GET', $path . '/invoices/invoices/' . $invoice_id . '?include[]=lines' ) );
		return null !== $inv && 1 !== (int) ( $inv['vis_state'] ?? 0 ) ? $inv : null;
	}

	/**
	 * The invoice in the answer to a read of one, or null when the billing system says there is no such invoice. Throws on
	 * an answer that holds neither: then nobody looked.
	 */
	public static function invoice_in( $data ): ?array {
		$inv = is_array( $data ) ? ( $data['response']['result']['invoice'] ?? null ) : null;
		if ( is_array( $inv ) && ( isset( $inv['invoiceid'] ) || isset( $inv['id'] ) ) ) {
			return $inv;
		}
		foreach ( is_array( $data ) ? (array) ( $data['response']['errors'] ?? [] ) : [] as $e ) {
			if ( is_array( $e ) && ( 1012 === (int) ( $e['errno'] ?? 0 ) || false !== stripos( (string) ( $e['message'] ?? '' ), 'not found' ) ) ) {
				return null;
			}
		}
		throw new \RuntimeException( 'unreadable' );
	}

	/**
	 * One raw invoice by its id as the billing system holds it now, a deleted or an archived one too, waiting at most
	 * $timeout seconds: for the copy's own re-check. Null when there is none, or this connection has no such read; throws when
	 * it cannot be read. The strict read is used, whose errors never name the address, which holds the id.
	 */
	public static function read_invoice_now( int $invoice_id, int $timeout ): ?array {
		$client = self::client();
		$path   = self::account_path();
		if ( $invoice_id <= 0 || ! $client || ! method_exists( $client, 'read_strict' ) || '' === $path ) {
			return null;
		}
		return self::invoice_in( $client->read_strict( $path . '/invoices/invoices/' . $invoice_id, [ 'include[]' => 'lines' ], $timeout ) );
	}

	/** One raw invoice by its number, or null when there is none. Throws when it cannot be read. */
	public static function find_invoice_by_number( string $number ): ?array {
		$number = trim( $number );
		if ( ! ZDZ_Doc_Number::ok( $number ) ) {
			return null;
		}
		list( $client, $path ) = self::account_reader();
		return self::numbered( $client->api_request( 'GET', $path . '/invoices/invoices?per_page=5&include[]=lines&search[invoice_number]=' . rawurlencode( $number ) ), $number );
	}

	/**
	 * The invoice with this number in the answer to a search for it (leading zeros ignored; deleted skipped; a live copy
	 * wins over an archived one), or null. Throws when the answer holds no list: a search that failed found nothing out.
	 */
	public static function numbered( $data, string $number ): ?array {
		$archived = null;
		foreach ( self::list_in( $data )[0] as $inv ) {
			if ( 1 === (int) ( $inv['vis_state'] ?? 0 ) || ! ZDZ_Doc_Number::same( $inv['invoice_number'] ?? '', $number ) ) {
				continue;
			}
			if ( 0 === (int) ( $inv['vis_state'] ?? 0 ) ) {
				return $inv;
			}
			$archived = $archived ?? $inv;
		}
		return $archived;
	}

	/**
	 * The invoice's customer link (the billing system's share link, which the customer opens
	 * without signing in), for a person to COPY into their own message; the app never opens it.
	 * '' when the billing system gives none (a draft has none).
	 */
	public static function share_link( int $invoice_id ): string {
		$client = self::client();
		$path   = self::account_path();
		if ( $invoice_id <= 0 || ! $client || ! method_exists( $client, 'api_request' ) || '' === $path ) {
			return '';
		}
		$data = $client->api_request( 'GET', $path . '/invoices/invoices/' . $invoice_id . '/share_link?share_method=share_link' );
		return self::share_link_from( $data );
	}

	/** The link out of the billing system's answer: only a whole https address on its own domain. Never built from a token. */
	public static function share_link_from( $data ): string {
		$cands = [];
		if ( is_array( $data ) ) {
			$cands[] = $data['response']['result']['share_link']['share_link'] ?? null;
			$cands[] = $data['response']['result']['share_link'] ?? null;
			$cands[] = $data['share_link']['share_link'] ?? null;
			$cands[] = $data['share_link'] ?? null;
		}
		foreach ( $cands as $c ) {
			if ( ! is_string( $c ) ) {
				continue;
			}
			$c = trim( $c );
			if ( preg_match( '#^https://([a-z0-9-]+\.)*freshbooks\.com/#i', $c ) && ! preg_match( '/[\s<>"\'`]/', $c ) ) {
				return $c;
			}
		}
		return '';
	}

	/**
	 * Harvest salesperson attribution codes from invoice free text: "(AB)",
	 * "(CD/EF)", "(A & B)", "(A and B)". What a code is: ZDZ_Compensation::is_code();
	 * capitalised here. Region / source tokens are filtered downstream against
	 * configured plans + the attribution reserved-token set.
	 *
	 * @param bool $capitals Only what is written in capitals, as a code is: "(AB)", not "(new)".
	 * @return string[]
	 */
	public static function harvest_codes( string $text, bool $capitals = false ): array {
		$wide  = class_exists( 'ZDZ_Compensation' ) && 'any' === ( ZDZ_Compensation::attribution()['codes'] ?? 'letters' );
		$codes = [];
		preg_match_all( '/\(([^()\s](?:[^()]*[^()\s])?)\)/', $text, $m );
		foreach ( $m[1] as $group ) {
			$words = [];
			if ( preg_match( '/^[A-Za-z]{2,4}(?:\s*(?:\/|&|and)\s*[A-Za-z]{2,4})*$/D', $group ) ) {
				$words = (array) preg_split( '/\s*(?:\/|&|and)\s*/i', $group );
			} elseif ( $wide ) {
				$words = (array) preg_split( '/\s*[\/&]\s*|\s+and\s+/iu', $group );
				$words = $words === array_filter( $words, [ 'ZDZ_Compensation', 'is_code' ] ) ? $words : [];
			}
			foreach ( $words as $w ) {
				$c = $wide ? ZDZ_Compensation::code_key( $w ) : strtoupper( trim( $w ) );
				if ( ( $wide ? '' !== $c : 1 === preg_match( '/^[A-Z]{2,4}$/', $c ) ) && ( ! $capitals || $c === trim( $w ) ) && ! in_array( $c, $codes, true ) ) {
					$codes[] = $c;
				}
			}
		}
		return $codes;
	}

	/** The codes that stand in one bracket together, "(AB/CD)": a list for each such bracket. @return array<int,string[]> */
	public static function codes_together( string $text ): array {
		$out = [];
		preg_match_all( '/\([^()]*(?:[\/&]|\band\b)[^()]*\)/iu', $text, $m );
		foreach ( $m[0] as $bracket ) {
			$codes = self::harvest_codes( $bracket );
			if ( count( $codes ) > 1 ) {
				$out[] = $codes;
			}
		}
		return $out;
	}

	/**
	 * The one person whose initials stand in a text without brackets ("... AB - Scheduled"); '' for none, and for two or
	 * more. A hint for the Coverage tab: a code somebody may have meant. Nobody is paid by it (ZCC_Attribution).
	 *
	 * Only initials of the roster are looked for, in the shape a code has (ZDZ_Compensation::attribution()), and never a
	 * reserved word: a place, a source, or a short word in capitals.
	 *
	 * @param string[]|null $roster The initials to look for; null reads the roster.
	 */
	public static function initials_in( string $text, ?array $roster = null ): string {
		$rules    = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::attribution() : [];
		$reserved = array_map( 'strtoupper', array_map( 'strval', (array) ( $rules['reserved_tokens'] ?? [] ) ) );
		$look     = array_diff( array_map( 'strtoupper', $roster ?? self::roster_initials() ), $reserved );
		if ( ! $look ) {
			return '';
		}
		$bare = (string) preg_replace( '/\([^)]*\)/', ' ', $text );   // codes in brackets are harvest_codes()'s
		$hits = [];
		foreach ( (array) preg_split( '/[^A-Za-z]+/', $bare, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$w = strtoupper( (string) $w );
			if ( strlen( $w ) > 1 && in_array( $w, $look, true ) && 1 === @preg_match( (string) ( $rules['code_format'] ?? '/^[A-Z]{2,4}$/' ), $w ) ) {
				$hits[ $w ] = true;
			}
		}
		return 1 === count( $hits ) ? (string) array_key_first( $hits ) : '';
	}

	/** The initials of the people on the roster, in capitals. Read once a request; none while there is no roster. */
	public static function roster_initials(): array {
		if ( ! isset( self::$memo['roster_initials'] ) ) {
			$all = [];
			if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
				try {
					$all = array_column( (array) ZDZ_Party::selectable_people(), 'initials' );
				} catch ( \Throwable $e ) {
					$all = [];
				}
			}
			self::$memo['roster_initials'] = array_values( array_unique( array_filter( array_map( static function ( $i ) {
				return strtoupper( trim( (string) $i ) );
			}, $all ), 'strlen' ) ) );
		}
		return self::$memo['roster_initials'];
	}

	/**
	 * Payability gate. A string status (v3_status → status) is authoritative;
	 * otherwise money decides (outstanding ≈ 0 ⇒ paid; 0 < outstanding < total ⇒
	 * partial). The integer code is never hand-mapped. An invoice the billing
	 * system collected by itself, from a saved card, is a paid one (pay_word()).
	 */
	public static function is_payable_status( array $raw, array $inv, array $statuses, float $tol ): bool {
		foreach ( [ $raw['v3_status'] ?? '', $inv['status'] ?? '', $raw['status'] ?? '' ] as $cand ) {
			$c = strtolower( trim( (string) $cand ) );
			if ( $c !== '' && ! ctype_digit( $c ) ) {
				return in_array( self::pay_word( $c ), $statuses, true ) || in_array( $c, $statuses, true );
			}
		}
		$outstanding = (float) ( $inv['outstanding'] ?? 0 );
		$total       = (float) ( $inv['total_amount'] ?? 0 );
		if ( $total > 0 && $outstanding <= $tol && in_array( 'paid', $statuses, true ) ) {
			return true;
		}
		if ( $outstanding > $tol && $outstanding < $total && in_array( 'partial', $statuses, true ) ) {
			return true;
		}
		return false;
	}

	/** A text status as the pay rules read it (ZDZ_Compensation::pay_word()). */
	public static function pay_word( string $status ): string {
		return class_exists( 'ZDZ_Compensation' ) && method_exists( 'ZDZ_Compensation', 'pay_word' ) ? ZDZ_Compensation::pay_word( $status ) : strtolower( trim( $status ) );
	}
}
