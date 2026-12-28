<?php
/**
 * Zorderz Surveys — what a batch reads from the billing system: the invoices of its window, and one
 * customer at a time.
 *
 * A person waits while these reads run, and a billing system can hiccup (a 502, a maintenance page, no
 * answer) or be down for days. Four rules:
 *
 *   1. A HICCUP IS ASKED AGAIN, after RETRY_WAITS, while a new try still fits. A hiccup is no answer at
 *      all, one of HICCUPS, or a 200 or 404 that is not the billing system's own JSON (a page something
 *      on the way sent). A refusal (401, 403) is not one: asking again cannot help.
 *   2. ONE CLOCK PER REQUEST. Hosts end a request at about a minute, and a request the host ends runs no
 *      catch block. So every try, the first included, is capped at what is left of REQUEST_BUDGET_S, none
 *      starts with less than its floor left, and a try that ran out its whole timeout is not repeated.
 *      Running out of time is said as that: it is never counted as a hiccup.
 *   3. IT STOPS ASKING WHEN NOBODY ANSWERS. After BREAKER_AFTER hiccups in a row that outlived their
 *      retries, no more customers are asked about in this request, and the service is paused for the next
 *      ones (Zdz_Service_Breaker). While it is paused one lookup per request is let through to see whether
 *      the billing system is back; any answer ends the pause.
 *   4. "THERE IS NONE" IS SAID ONLY WHEN THE BILLING SYSTEM SAID IT. A customer it could not be asked
 *      about ('failed') is told apart from one it does not have ('not_found'): only the second may be
 *      remembered, or a hiccup in the middle of a batch would keep a customer from ever being surveyed.
 *
 * Reads only: nothing here writes to the billing system. What a person reads when a read fails is a plain
 * sentence, never the page that came back; the log gets the status.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The invoice list could not be read. The message is the sentence for the person. */
class ZSV_Billing_Trouble extends RuntimeException {}

class ZSV_Billing {

	/** The name this reader pauses under (Zdz_Service_Breaker). */
	const SERVICE = 'surveys_billing';

	/** Answers that are asked again. */
	const HICCUPS = array( 429, 500, 502, 503, 504, 520, 521, 522, 523, 524 );

	/** Seconds before the second and the third try; a 429's Retry-After is honoured up to RETRY_AFTER_MAX_S. */
	const RETRY_WAITS       = array( 2, 5 );
	const RETRY_AFTER_MAX_S = 10;

	/** Seconds these reads may take in one request, counted from when the reader was made. */
	const REQUEST_BUDGET_S = 50;

	/** One invoice page and one customer: the longest a try may take, and the least that must be left to start one. */
	const PAGE_TIMEOUT_S   = 30;
	const MIN_PAGE_S       = 8;
	const LOOKUP_TIMEOUT_S = 15;
	const MIN_LOOKUP_S     = 3;

	/** A quick lookup: one second try of at most QUICK_TIMEOUT_S, and only when the first failed within QUICK_FAIL_S. */
	const QUICK_TIMEOUT_S = 5;
	const QUICK_FAIL_S    = 3;

	/** Hiccups in a row before this request stops asking; how long the next ones are told; and after a whole list failed. */
	const BREAKER_AFTER = 2;
	const DOWN_FOR_S    = 180;
	const DOWN_OUTAGE_S = 900;

	/** The most pages one list may take (a list that never ends is not a list). */
	const MAX_PAGES = 200;

	/** Tests: callables in place of sleep() and microtime( true ). */
	public static $sleeper = null;
	public static $clock   = null;

	/** @var string Why the last customer() gave nobody: '' it did, 'not_found' (the billing system said so), 'failed'. */
	public $status = '';

	/** @var string Why the last invoices() threw: '' it did not, 'hiccup', 'refused', 'not_connected', 'time', 'other'. */
	public $failure = '';

	/** @var int Lookups the billing system refused in this request (401, 403, or no connection at all). */
	public $refused = 0;

	/** @var int Requests made, every try counted; and tries the last read took (0: there was no time for one). */
	public $requests = 0;
	public $tries    = 0;

	/** @var object|null The platform's billing client. */
	private $client;

	private $born;
	private $in_a_row    = 0;
	private $probed      = false;
	private $quick       = false;
	private $out_of_time = false;

	/** @var array<int,array> Customers asked about in this request: id => [ customer|null, status ]. */
	private $asked = array();

	public function __construct( $client = null ) {
		$this->client = is_object( $client ) ? $client : null;
		$this->born   = self::now();
	}

	/** Is there a billing connection to ask with? */
	public function connected(): bool {
		$c = $this->client;
		if ( null === $c || ( method_exists( $c, 'is_configured' ) && ! $c->is_configured() ) ) {
			return false;
		}
		return method_exists( $c, 'invoices_answer' ) || method_exists( $c, 'get_invoices' );
	}

	/* ── the invoice list ───────────────────────────────────────── */

	/**
	 * Every invoice the list request gives, page by page, deleted ones left out.
	 *
	 * @param array $params The list request's parameters (the page is set here).
	 * @return array[] Invoices as the billing system has them.
	 * @throws ZSV_Billing_Trouble When any page cannot be read. Never a list cut short.
	 */
	public function invoices( array $params ): array {
		$this->failure = '';
		if ( ! $this->connected() ) {
			$this->failure = 'not_connected';
			throw new ZSV_Billing_Trouble( self::not_connected_sentence() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: a sentence the request answers with as JSON, and the page shows as text.
		}
		$out = array();
		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$a = $this->read( 'invoices', array( 'page' => $page ) + $params, (float) self::PAGE_TIMEOUT_S, (float) self::MIN_PAGE_S );
			if ( null === $a ) {
				$this->give_up( 'time', $a );
			}
			if ( 200 !== $a['code'] ) {
				$refused = 401 === $a['code'] || 403 === $a['code'];
				$this->give_up( self::is_hiccup( $a ) ? 'hiccup' : ( $refused ? 'refused' : 'other' ), $a );
			}
			$result = self::list_of( $a['data'] );
			if ( null === $result ) {
				$this->give_up( 'hiccup', $a );   // a page with no list on it is never "no invoices"
			}
			foreach ( $result['invoices'] as $inv ) {
				if ( is_array( $inv ) && 1 !== (int) ( $inv['vis_state'] ?? 0 ) ) {
					$out[] = $inv;
				}
			}
			if ( $page >= max( 1, (int) ( $result['pages'] ?? 1 ) ) ) {
				return $out;
			}
		}
		$this->give_up( 'other', array( 'code' => 200, 'data' => null, 'error' => 'the list does not end', 'retry_after' => 0 ) );
	}

	/** The part of an answer that holds the list, in any of the shapes a billing client gives it; null when there is none. */
	private static function list_of( $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}
		foreach ( array( $data['response']['result'] ?? null, $data['result'] ?? null, $data ) as $r ) {
			if ( is_array( $r ) && isset( $r['invoices'] ) && is_array( $r['invoices'] ) ) {
				return $r;
			}
		}
		return null;
	}

	/** @throws ZSV_Billing_Trouble Always: the list could not be read, in the person's words. */
	private function give_up( string $kind, ?array $a ): void {
		$this->failure = $kind;
		$code          = null === $a ? 0 : (int) $a['code'];
		error_log( sprintf( 'Zorderz Surveys: the invoice list could not be read (%s, status %d, %d tries).', $kind, $code, $this->tries ) );
		throw new ZSV_Billing_Trouble( self::list_sentence( $kind, $code, $this->tries > 1, self::said( $a['data'] ?? null ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: a sentence the request answers with as JSON, and the page shows as text.
	}

	/* ── one customer ───────────────────────────────────────────── */

	/**
	 * One customer by their billing id, asked about once per request however many of their invoices are in
	 * the batch. Null when there is none to give, and then $status says whether the billing system said so
	 * ('not_found') or could not be asked ('failed').
	 *
	 * @param bool $quick The site's own copy can stand in, so a slow failure is paid once: see QUICK_TIMEOUT_S.
	 */
	public function customer( int $id, bool $quick = false ): ?array {
		if ( isset( $this->asked[ $id ] ) ) {
			$this->status = $this->asked[ $id ][1];
			return $this->asked[ $id ][0];
		}
		$this->quick = $quick;
		try {
			$c = $this->look_up( $id );
		} finally {
			$this->quick = false;
		}
		// A failure is kept too: a customer with two invoices cannot trip the breaker alone.
		$this->asked[ $id ] = array( $c, $this->status );
		return $c;
	}

	private function look_up( int $id ): ?array {
		$this->status = 'failed';
		if ( ! $this->connected() ) {
			$this->refused++;
			return null;
		}
		if ( $this->is_down() ) {
			if ( $this->in_a_row >= self::BREAKER_AFTER || $this->probed ) {
				return null;
			}
			$this->probed = true;   // the one lookup that sees whether the billing system is back
		}
		$a = $this->read( 'customer', $id, (float) self::LOOKUP_TIMEOUT_S, (float) self::MIN_LOOKUP_S );
		if ( null === $a ) {
			return null;
		}
		$r = is_array( $a['data']['response'] ?? null ) ? $a['data']['response'] : null;
		if ( 404 === $a['code'] ) {
			if ( $r && ! empty( $r['errors'] ) ) {
				$this->status = 'not_found';
			}
			return null;
		}
		if ( 200 !== $a['code'] || null === $r || ! empty( $r['errors'] ) ) {
			return null;
		}
		if ( isset( $r['result']['client'] ) && is_array( $r['result']['client'] ) ) {
			$this->status = '';
			return $r['result']['client'];
		}
		if ( isset( $r['result'] ) && is_array( $r['result'] ) ) {
			$this->status = 'not_found';   // it answered, with no customer in it
		}
		return null;
	}

	/* ── one read, asked again after a hiccup ───────────────────── */

	/**
	 * @param string $what    'invoices' (one page, $arg its parameters) or 'customer' ($arg the id).
	 * @param float  $timeout The longest one try may take.
	 * @param float  $floor   No try starts with less than this left in the request.
	 * @return array|null The last answer, whatever it was; null when the request ran out of time for one.
	 */
	private function read( string $what, $arg, float $timeout, float $floor ): ?array {
		$waits       = $this->is_down() ? array() : ( $this->quick ? array( 2 ) : self::RETRY_WAITS );
		$last        = null;
		$this->tries = 0;
		for ( $try = 0; ; $try++ ) {
			$left = $this->left();
			if ( $left < $floor ) {
				return null === $last ? $this->ran_out() : $this->hiccuped( $last );
			}
			$this->tries = $try + 1;
			$this->requests++;
			$prev = $last;
			$cut  = $left < $timeout;
			$t0   = self::now();
			$last = $this->ask( $what, $arg, min( $this->quick && $try > 0 ? (float) self::QUICK_TIMEOUT_S : $timeout, $left ) );
			if ( ! self::is_hiccup( $last ) ) {
				$this->answered( $last['code'] );
				return $last;
			}
			$timed_out = 0 === $last['code'] && 1 === preg_match( '/timed out|cURL error 28/i', $last['error'] );
			if ( $timed_out && null !== $prev ) {
				return $this->hiccuped( $prev );   // the earlier answer (a 502, say) is what happened, not the wait after it
			}
			if ( $timed_out && $cut && ( 'customer' !== $what || $left < $timeout / 2 ) ) {
				// Cut short by this request's own limit. A lookup answers in about a second, so one given half its
				// time or more and silent throughout is a hiccup all the same; an invoice page is not.
				return $this->ran_out();
			}
			if ( $timed_out || $try >= count( $waits ) || ( $this->quick && self::now() - $t0 > self::QUICK_FAIL_S ) ) {
				return $this->hiccuped( $last );
			}
			$wait = $waits[ $try ];
			if ( 429 === $last['code'] && ! $this->quick ) {
				$wait = min( max( $wait, $last['retry_after'] ), self::RETRY_AFTER_MAX_S );
			}
			if ( $this->left() < $wait + $floor ) {
				return $this->hiccuped( $last );
			}
			error_log( sprintf( 'Zorderz Surveys: the billing system %s; asking again in %d s.', $last['code'] > 0 ? 'answered ' . $last['code'] : 'did not answer', $wait ) );
			self::wait( $wait );
		}
	}

	/** One request through the platform's billing client: { code, data, error, retry_after }. */
	private function ask( string $what, $arg, float $timeout ): array {
		$c = $this->client;
		if ( 'customer' === $what && method_exists( $c, 'client_answer' ) ) {
			$a = $c->client_answer( (int) $arg, $timeout );
		} elseif ( 'invoices' === $what && method_exists( $c, 'invoices_answer' ) ) {
			$a = $c->invoices_answer( (array) $arg, $timeout );
		} else {
			// A client that gives the decoded body or null, and no status (a theme older than this app): an error it
			// reports is "could not be asked", never "there is no such customer".
			$data = null;
			if ( 'invoices' === $what && method_exists( $c, 'get_invoices' ) ) {
				$data = $c->get_invoices( (array) $arg );
			} elseif ( 'customer' === $what && method_exists( $c, 'api_request' ) && method_exists( $c, 'account' ) ) {
				$data = $c->api_request( 'GET', '/accounting/account/' . rawurlencode( (string) $c->account() ) . '/users/clients/' . (int) $arg );
			}
			$a = array( 'code' => ! is_array( $data ) ? 0 : ( empty( $data['response']['errors'] ) ? 200 : 400 ), 'data' => $data );
		}
		return array(
			'code'        => (int) ( $a['code'] ?? 0 ),
			'data'        => is_array( $a['data'] ?? null ) ? $a['data'] : null,
			'error'       => (string) ( $a['error'] ?? '' ),
			'retry_after' => (int) ( $a['retry_after'] ?? 0 ),
		);
	}

	/** Is this answer a hiccup: no answer, one of HICCUPS, or a 200 or 404 the billing system itself did not send? */
	private static function is_hiccup( array $a ): bool {
		if ( 0 === $a['code'] || in_array( $a['code'], self::HICCUPS, true ) ) {
			return true;
		}
		if ( 200 !== $a['code'] && 404 !== $a['code'] ) {
			return false;
		}
		return null === $a['data'] || ( ! is_array( $a['data']['response'] ?? null ) && null === self::list_of( $a['data'] ) );
	}

	/** No time left in this request to ask: not a hiccup, and the billing system is not to blame. */
	private function ran_out(): ?array {
		$this->out_of_time = true;
		return null;
	}

	/** A hiccup outlived its retries: counted, and at BREAKER_AFTER in a row the next requests are told. */
	private function hiccuped( array $answer ): array {
		$this->in_a_row++;
		if ( self::BREAKER_AFTER === $this->in_a_row ) {
			self::pause_service( self::DOWN_FOR_S, 'two billing reads in a row failed' );
		}
		return $answer;
	}

	/** The billing system answered (a refusal is an answer): the count starts again and a pause ends. */
	private function answered( int $code ): void {
		$this->in_a_row = 0;
		if ( 401 === $code || 403 === $code ) {
			$this->refused++;
		}
		if ( self::is_paused() ) {
			Zdz_Service_Breaker::record_success( self::SERVICE );
		}
	}

	/* ── what this request knows about the billing system ───────── */

	private static function is_paused(): bool {
		return class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( self::SERVICE );
	}

	private static function pause_service( int $seconds, string $why ): void {
		if ( class_exists( 'Zdz_Service_Breaker' ) && method_exists( 'Zdz_Service_Breaker', 'pause' ) ) {
			Zdz_Service_Breaker::pause( self::SERVICE, $seconds, $why );
		}
	}

	/** Is the billing system to be treated as down: it hiccuped twice here, or an earlier request found so? */
	public function is_down(): bool {
		return $this->in_a_row >= self::BREAKER_AFTER || self::is_paused();
	}

	/**
	 * A whole invoice list failed after its retries: down for the rest of this request and, for longer than
	 * after two lookups, for the next ones, which then read the site's own copies at once.
	 */
	public function mark_down(): void {
		$this->in_a_row = max( $this->in_a_row, self::BREAKER_AFTER );
		self::pause_service( self::DOWN_OUTAGE_S, 'the invoice list could not be read' );
	}

	/** Hiccups in a row so far. A batch hands them on to its next request, where one more makes BREAKER_AFTER. */
	public function hiccups(): int {
		return $this->in_a_row;
	}
	public function carry( int $hiccups ): void {
		$this->in_a_row = max( $this->in_a_row, min( self::BREAKER_AFTER - 1, max( 0, $hiccups ) ) );
	}

	/** Did a read in this request run out of time? */
	public function ran_out_of_time(): bool {
		return $this->out_of_time;
	}

	/* ── words ──────────────────────────────────────────────────── */

	public static function not_connected_sentence(): string {
		return __( 'The billing system is not connected. An administrator connects it under Zorderz → Credentials.', 'zorderz' );
	}

	/**
	 * What a person reads when the invoice list could not be read. Pure.
	 *
	 * @param string $kind  hiccup | refused | time | other.
	 * @param int    $code  The status, 0 when there was no answer.
	 * @param bool   $again Was it asked more than once? Said only when it was.
	 * @param string $said  The billing system's own words, when its answer had any.
	 */
	public static function list_sentence( string $kind, int $code, bool $again = false, string $said = '' ): string {
		$more = $again ? __( ', even after asking again', 'zorderz' ) : '';
		if ( 'time' === $kind ) {
			return __( 'The billing system was answering too slowly, so the invoice list could not be read in time. Nothing was changed. Try again in a few minutes. If it keeps happening, a shorter billing lookback (Surveys settings) makes the list shorter.', 'zorderz' );
		}
		if ( 'hiccup' === $kind && 0 === $code ) {
			/* translators: %s: empty, or ", even after asking again" */
			$s = sprintf( __( 'The billing system did not answer%s, so no invoices could be read. Nothing was changed. Try again in a few minutes.', 'zorderz' ), $more );
		} elseif ( 'hiccup' === $kind && in_array( $code, self::HICCUPS, true ) ) {
			/* translators: 1: the status it answered (502), 2: empty, or ", even after asking again" */
			$s = sprintf( __( 'The billing system is having trouble right now (it answered %1$d%2$s), so no invoices could be read. Nothing was changed. Try again in a few minutes; its status page may say more.', 'zorderz' ), $code, $more );
		} elseif ( 'hiccup' === $kind ) {
			/* translators: %s: empty, or ", even after asking again" */
			$s = sprintf( __( 'The billing system answered with a page that is not its invoice list%s, so no invoices could be read. Nothing was changed. Try again in a few minutes.', 'zorderz' ), $more );
		} elseif ( 'refused' === $kind ) {
			/* translators: %d: the status it answered (401) */
			$s = sprintf( __( 'The billing system refused the request (%d), so no invoices could be read. Nothing was changed. Its connection may need to be renewed under Zorderz → Credentials.', 'zorderz' ), $code );
		} else {
			/* translators: %d: the status it answered */
			$s = sprintf( __( 'The billing system answered %d, so no invoices could be read. Nothing was changed.', 'zorderz' ), $code );
		}
		/* translators: %s: the billing system's own words */
		return '' === $said ? $s : $s . ' ' . sprintf( __( 'It said: %s', 'zorderz' ), $said );
	}

	/** The billing system's own error message in an answer, as one short line of text, or ''. */
	private static function said( $data ): string {
		$e = is_array( $data ) ? ( $data['response']['errors'] ?? ( $data['errors'] ?? null ) ) : null;
		$m = is_array( $e ) && isset( $e[0]['message'] ) && is_scalar( $e[0]['message'] ) ? (string) $e[0]['message'] : '';
		$m = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $m ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $m, 0, 160 ) : substr( $m, 0, 160 );
	}

	/* ── the clock ──────────────────────────────────────────────── */

	/** Seconds left of this request's share for the billing system. */
	private function left(): float {
		return self::REQUEST_BUDGET_S - ( self::now() - $this->born );
	}

	/** Now, in seconds (the clock everything a batch times is timed on). */
	public static function now(): float {
		return null !== self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	private static function wait( int $seconds ): void {
		if ( null !== self::$sleeper ) {
			call_user_func( self::$sleeper, $seconds );
			return;
		}
		sleep( $seconds );
	}
}
