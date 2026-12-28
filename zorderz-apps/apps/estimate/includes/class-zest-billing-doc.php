<?php
/**
 * ZEST_Billing_Doc - one estimate or invoice in the billing system, read and written by its id.
 *
 * The connection (credentials, token refresh) is the theme's ZDZ_Core_FreshBooks; this class only shapes the calls the
 * estimate app makes on one document:
 *
 *   read( kind, id )               the document with its lines, as the billing system has it now, or null. The answer
 *                                  must be the document asked for (its id), else null: a provider that ignores a filter
 *                                  never hands back someone else's document. One that comes without its lines is no answer
 *                                  either: taken for a document that has none, the next change would leave only itself on it.
 *   fetch( kind, id, number )      the same document, by its id or its number, and whether the billing system answered at
 *                                  all: { doc, why }. A "no" (not found, not allowed) is an answer; no connection, a
 *                                  server error, too many requests and a refused sign-in are not.
 *                                  An estimate goes through ZEST_Away while that is on (or a change of it waits here):
 *                                  read(), fetch(), put() and email() then answer for the estimate as it is to be.
 *   put( kind, id, fields )        write only these top-level fields (notes, terms, lines, ...). Lines are written as
 *                                  given, every field of each line kept; the document's date rides along so a save never
 *                                  moves it. Gate codes are cut from every word first (zest_billing_outgoing). When no answer
 *                                  comes, the document is read again, and what it says decides (ZEST_Lost_Answer).
 *   email( id, to )                the billing system emails the estimate to the customer. Its copy is checked for gate
 *                                  codes first; when one cannot be taken out, nothing is sent.
 *   set_location_codes( lines, c ) pure: the lines with the location line's codes replaced, or null when there is no
 *                                  single location line to change.
 *   client( id )                   the billing system's own record of one customer, by its id: the record, null when
 *                                  there is none (or another one answered), false when it could not be read.
 *   put_client( id, fields )       write only these fields of one customer's record.
 *   with_activity( id )            an estimate with what happened to it there and what was written on it.
 *   with_log( id, seconds )        an invoice with what happened to it there (sent, opened, reminded), for Projects.
 *   probe_customer_link( number )  an administrator's check: does the billing system give ONE test customer's estimate
 *                                  a link a customer can open? Refused for any other customer before anything that
 *                                  could change the estimate is asked. Nothing is stored.
 *
 * Never throws; every failure is null / ok false with a plain reason, and nothing is logged but ids and HTTP codes.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-lost-answer.php';

class ZEST_Billing_Doc {

	/** @var callable|null tests: (method, path, body) => decoded answer */
	public static $transport = null;

	/** @var string|null tests: the billing account id (null reads it from the platform's settings) */
	public static $account = null;

	private static function account(): string {
		if ( null !== self::$account ) {
			return preg_replace( '/[^A-Za-z0-9]/', '', (string) self::$account );
		}
		if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_fb_account_id' ) ) {
			return preg_replace( '/[^A-Za-z0-9]/', '', (string) ZDZ_Core_Settings::get_fb_account_id() );
		}
		return '';
	}

	private static function call( string $method, string $path, array $body = array() ) {
		if ( is_callable( self::$transport ) ) {
			return call_user_func( self::$transport, $method, $path, $body );
		}
		$client = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::client() : null;
		if ( ! $client || ! method_exists( $client, 'api_request' ) ) {
			return null;
		}
		try {
			return $client->api_request( $method, $path, $body );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private static function path( string $kind, string $id ): string {
		$acct = self::account();
		if ( '' === $acct || ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || ! preg_match( '/^[1-9][0-9]{0,18}$/', $id ) ) {
			return '';
		}
		$plural = $kind . 's';
		return '/accounting/account/' . $acct . '/' . $plural . '/' . $plural . '/' . $id;
	}

	public static function available(): bool {
		return is_callable( self::$transport ) || ( '' !== self::account() && class_exists( 'ZEST_FreshBooks' ) && ZEST_FreshBooks::is_configured() );
	}

	/** The document with its lines, or null (not configured, not found, another document answered). An estimate with a change that waits, or while the billing system does not answer: as ZEST_Away has it. */
	public static function read( string $kind, string $id ): ?array {
		if ( self::from_away( $kind, $id ) ) {
			return ZEST_Away::read( $id );
		}
		return self::read_there( $kind, $id );
	}

	/** Does ZEST_Away stand between us and this estimate (a change of it waits, or it goes on while there is no answer)? */
	private static function from_away( string $kind, string $id ): bool {
		return 'estimate' === $kind && class_exists( 'ZEST_Away' ) && self::available() && ZEST_Away::stands_in( $id );
	}

	/** As it is in the billing system itself. */
	private static function read_there( string $kind, string $id ): ?array {
		$path = self::path( $kind, $id );
		if ( '' === $path ) {
			return null;
		}
		$resp = self::call( 'GET', $path . '?include[]=lines' );
		$doc  = is_array( $resp ) ? ( $resp['response']['result'][ $kind ] ?? null ) : null;
		if ( ! is_array( $doc ) ) {
			return null;
		}
		$got = (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) );
		return $got === $id && is_array( $doc['lines'] ?? null ) ? $doc : null;
	}

	/** An estimate with its lines, what happened to it there (audit_logs) and what was written on it (comments), or null. */
	public static function with_activity( string $id ): ?array {
		if ( class_exists( 'ZEST_Away' ) && ( ZEST_Away::is_silent( (int) get_current_user_id() ) || ZEST_Away::changed_here( $id ) ) ) {
			return null;   // no answer to wait for, or the estimate reads otherwise here than there
		}
		$path = self::path( 'estimate', $id );
		$resp = '' !== $path ? self::call( 'GET', $path . '?include[]=lines&include[]=audit_logs&include[]=comments' ) : null;
		$doc  = is_array( $resp ) ? ( $resp['response']['result']['estimate'] ?? null ) : null;
		return is_array( $doc ) && (string) ( $doc['id'] ?? ( $doc['estimateid'] ?? '' ) ) === $id ? $doc : null;
	}

	/**
	 * An invoice with what happened to it there (audit_logs: sent, opened by the customer, reminded), or null when it was not
	 * given. An answer without a log comes back as it is: the log is then not known.
	 *
	 * @param int $seconds how long to wait
	 */
	public static function with_log( string $id, int $seconds = 8 ): ?array {
		$path = self::path( 'invoice', $id );
		if ( '' === $path || ! self::available() ) {
			return null;
		}
		$client = is_callable( self::$transport ) ? null : ZEST_FreshBooks::client();
		try {
			$resp = $client && method_exists( $client, 'read_strict' ) ? $client->read_strict( $path, array( 'include[]' => 'audit_logs' ), $seconds ) : self::call( 'GET', $path . '?include[]=audit_logs' );
		} catch ( \Throwable $e ) {
			return null;
		}
		$doc = is_array( $resp ) ? ( $resp['response']['result']['invoice'] ?? null ) : null;
		return is_array( $doc ) && (string) ( $doc['id'] ?? ( $doc['invoiceid'] ?? '' ) ) === $id ? $doc : null;
	}

	/** Why nothing is changed on a document, or sent: it was deleted or archived in the billing system. '' when it is there. */
	public static function gone( array $doc, string $number ): string {
		$vis = (int) ( $doc['vis_state'] ?? 0 );
		if ( 1 === $vis ) {
			/* translators: %s: an estimate's number */
			return sprintf( __( 'Estimate #%s was deleted in the billing system, so it is not changed or sent. If the customer still needs it, make a new one.', 'zorderz' ), $number );
		}
		/* translators: %s: an estimate's number */
		return 0 === $vis ? '' : sprintf( __( 'Estimate #%s is archived in the billing system, so it is not changed or sent. Bring it back there first.', 'zorderz' ), $number );
	}

	/** A number as the billing system is asked for it: a plain one without the zeros in front; '' when it is none. */
	private static function number( string $number ): string {
		$n = ZDZ_Doc_Number::bare( $number );
		return ctype_digit( $n ) ? ltrim( $n, '0' ) : $n;
	}

	/**
	 * A document by its number (the billing system's own search): the one whose number is exactly this (leading zeros
	 * aside) and that is not deleted; null when there is none; false when the billing system can't be read.
	 *
	 * @return array|null|false
	 */
	public static function find_by_number( string $kind, string $number ) {
		$number = self::number( $number );
		$acct   = self::account();
		if ( '' === $number || ! in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
			return null;
		}
		if ( '' === $acct || ! self::available() ) {
			return false;
		}
		$plural = $kind . 's';
		$resp   = self::call( 'GET', '/accounting/account/' . $acct . '/' . $plural . '/' . $plural . '?include[]=lines&search[' . $kind . '_number]=' . rawurlencode( $number ) );
		if ( ! is_array( $resp ) ) {
			return false;
		}
		foreach ( (array) ( $resp['response']['result'][ $plural ] ?? array() ) as $d ) {
			if ( is_array( $d ) && ZDZ_Doc_Number::same( $d[ $kind . '_number' ] ?? '', $number ) && 1 !== (int) ( $d['vis_state'] ?? 0 ) ) {
				return $d;
			}
		}
		return null;
	}

	/**
	 * One document by its id (else its number), and why when there is none: '' the billing system answered (doc null: it
	 * has no such document, or not for this account), 'off' not connected, 'signin' the sign-in was refused, 'down' it did
	 * not answer (no connection, a server error, too many requests, an answer that is not one). Never throws.
	 *
	 * @param int $timeout seconds to wait
	 * @return array{doc:?array,why:string}
	 */
	public static function fetch( string $kind, string $id, string $number = '', int $timeout = 30 ): array {
		if ( 'estimate' === $kind && '' !== $id && class_exists( 'ZEST_Away' ) && ZEST_Away::changed_here( $id ) ) {
			return array( 'doc' => ZEST_Away::read( $id ), 'why' => '' );
		}
		return self::fetch_there( $kind, $id, $number, $timeout );
	}

	/**
	 * fetch(), as it is in the billing system itself, whatever waits here. $sure: an answer that has neither the document nor a
	 * refusal is no answer ('down'), and not "there is none", and so is one without the document's lines: for whoever would
	 * act on that. $code: set to the HTTP code of a refusal (403: this connection may not read it), else 0.
	 */
	public static function fetch_there( string $kind, string $id, string $number = '', int $timeout = 30, bool $sure = false, int &$code = 0 ): array {
		$code   = 0;
		$no     = static function ( string $said ) use ( &$code ): array {
			$code = preg_match( '/\(HTTP (\d{3})\)/', $said, $m ) ? (int) $m[1] : 0;
			return array( 'doc' => null, 'why' => self::why_not( $said ) );
		};
		$none   = array( 'doc' => null, 'why' => '' );
		$number = self::number( $number );
		if ( ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || ( '' === $id && '' === $number ) ) {
			return $none;
		}
		if ( '' === self::account() || ! self::available() ) {
			return array( 'doc' => null, 'why' => 'off' );
		}
		$plural = $kind . 's';
		$path   = '' !== $id ? self::path( $kind, $id ) : '/accounting/account/' . self::account() . '/' . $plural . '/' . $plural;
		if ( '' === $path ) {
			return $none;
		}
		$query = '' !== $id ? array( 'include[]' => 'lines' ) : array( 'include[]' => 'lines', 'search[' . $kind . '_number]' => $number );
		if ( is_callable( self::$transport ) ) {
			$resp = call_user_func( self::$transport, 'GET', $path . '?include[]=lines' . ( '' !== $id ? '' : '&search[' . $kind . '_number]=' . rawurlencode( $number ) ), array() );
			if ( ! is_array( $resp ) ) {
				return is_string( $resp ) ? $no( $resp ) : array( 'doc' => null, 'why' => 'down' );
			}
		} else {
			$client = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::client() : null;
			if ( ! $client || ! method_exists( $client, 'read_strict' ) ) {
				return array( 'doc' => '' !== $id ? self::read( $kind, $id ) : ( self::find_by_number( $kind, $number ) ?: null ), 'why' => '' );
			}
			try {
				$resp = $client->read_strict( $path, $query, $timeout );
			} catch ( \Throwable $e ) {
				return $no( $e->getMessage() );
			}
		}
		if ( '' !== $id ) {
			$doc = $resp['response']['result'][ $kind ] ?? null;
			if ( ! is_array( $doc ) || (string) ( $doc['id'] ?? ( $doc[ $kind . 'id' ] ?? '' ) ) !== $id ) {
				return array( 'doc' => null, 'why' => $sure ? 'down' : '' );
			}
			return ! $sure || is_array( $doc['lines'] ?? null ) ? array( 'doc' => $doc, 'why' => '' ) : array( 'doc' => null, 'why' => 'down' );   // it is there, and did not come whole
		}
		foreach ( (array) ( $resp['response']['result'][ $plural ] ?? array() ) as $d ) {
			if ( is_array( $d ) && ZDZ_Doc_Number::same( $d[ $kind . '_number' ] ?? '', $number ) && 1 !== (int) ( $d['vis_state'] ?? 0 ) ) {
				return array( 'doc' => $d, 'why' => '' );
			}
		}
		return $none;
	}

	/** What a failed read means, from the message the platform's client gives ("... (HTTP 503)"): '' | 'signin' | 'down'. */
	private static function why_not( string $message ): string {
		if ( ! preg_match( '/\(HTTP (\d{3})\)/', $message, $m ) ) {
			return 'down';   // no HTTP answer at all, or one that could not be read
		}
		$code = (int) $m[1];
		return 401 === $code ? 'signin' : ( $code >= 500 || 429 === $code ? 'down' : '' );
	}

	/* ------------------------------------------------------------ what a reader of changes needs to know of this provider */

	/** Where this billing system answers. An address that only contains it is not it. */
	const API = 'https://api.freshbooks.com/accounting/';

	/** Its own clock: the day its "changed since" filter is read in. */
	const CLOCK = 'America/New_York';

	/** The one document an address of the billing system names: [ kind, id ], or null. */
	public static function doc_in_url( $url ): ?array {
		if ( ! is_string( $url ) || 0 !== strpos( $url, self::API ) ) {
			return null;
		}
		return preg_match( '#/(estimates|invoices)/\1/(\d+)(?:[/?]|$)#', $url, $m ) ? array( 'estimates' === $m[1] ? 'estimate' : 'invoice', $m[2] ) : null;
	}

	/** When the billing system says a document last changed, by its own clock ("Y-m-d H:i:s", only ever compared with itself), or ''. */
	public static function stamp_of( array $doc ): string {
		$v = $doc['updated'] ?? '';
		return is_string( $v ) && preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $v, $m ) ? $m[1] . ' ' . $m[2] : '';
	}

	/** Has an invoice been made from this estimate? Its own words for it, or its status number for "invoiced" (6). */
	public static function is_invoiced( array $estimate ): bool {
		foreach ( array( 'display_status', 'ui_status', 'v3_status' ) as $k ) {
			if ( is_string( $estimate[ $k ] ?? null ) && 'invoiced' === strtolower( $estimate[ $k ] ) ) {
				return true;
			}
		}
		$flag = $estimate['invoiced'] ?? '';
		return ( is_scalar( $flag ) && true === filter_var( $flag, FILTER_VALIDATE_BOOLEAN ) ) || 6 === ( is_numeric( $estimate['status'] ?? '' ) ? (int) $estimate['status'] : 0 );
	}

	/** The whole day, on its clock, that is surely before $time. */
	public static function day_before( int $time ): string {
		return ( new DateTimeImmutable( '@' . ( $time - 86400 ) ) )->setTimezone( new DateTimeZone( self::CLOCK ) )->format( 'Y-m-d' );
	}

	/**
	 * One page of documents with their lines, never without a bound: $search is { updated_min } (changed since that day) or
	 * { date_min } (dated since it), and { customerid } beside either: one customer's, which it does not always keep to, so whoever
	 * asks looks at each. $archived: the archived ones instead. { items, pages }, or null when it did not answer.
	 */
	public static function list_page( string $kind, array $search, int $page, bool $archived, int $timeout ): ?array {
		$ask = array_filter( array_intersect_key( $search, array( 'updated_min' => 1, 'date_min' => 1 ) ), static function ( $d ) {
			return is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d );
		} );
		if ( ! $ask || ! in_array( $kind, array( 'estimate', 'invoice' ), true ) ) {
			return null;
		}
		$ask += $archived ? array( 'vis_state' => 2 ) : array();
		$ask += preg_match( '/^[1-9]\d{0,18}$/', (string) ( $search['customerid'] ?? '' ) ) ? array( 'customerid' => (string) $search['customerid'] ) : array();
		if ( is_callable( self::$transport ) ) {
			$got = call_user_func( self::$transport, 'LIST', $kind, $ask + array( 'page' => $page ) );
		} else {
			$client = class_exists( 'ZEST_FreshBooks' ) && self::available() ? ZEST_FreshBooks::client() : null;
			if ( ! $client || ! method_exists( $client, 'list_page' ) ) {
				return null;
			}
			try {
				$got = $client->list_page( $kind . 's', $ask, max( 1, $page ), $timeout );
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		return is_array( $got ) && is_array( $got['items'] ?? null ) ? array( 'items' => array_values( array_filter( $got['items'], 'is_array' ) ), 'pages' => max( 1, (int) ( $got['pages'] ?? 1 ) ) ) : null;
	}

	/**
	 * Write these fields. Returns { ok, doc, error }; and unsure with sent (the fields as they were sent) when nobody can tell
	 * whether they are there. The date the document already has rides along when $fields has none (pass create_date to keep it;
	 * read() gives it).
	 */
	public static function put( string $kind, string $id, array $fields, string $create_date = '' ): array {
		$path = self::path( $kind, $id );
		if ( '' === $path || ! $fields ) {
			return array( 'ok' => false, 'doc' => null, 'error' => __( 'The billing system is not connected, or the document is not known.', 'zorderz' ) );
		}
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) {
			return array( 'ok' => false, 'doc' => null, 'error' => __( 'Not available in Privacy View.', 'zorderz' ) );
		}
		$allowed = array_intersect_key( $fields, array_flip( array( 'notes', 'terms', 'lines', 'po_number', 'create_date', 'discount_value' ) ) );
		if ( '' !== $create_date && ! isset( $allowed['create_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $create_date ) ) {
			$allowed['create_date'] = $create_date;
		}
		/**
		 * Every word on its way to the billing system (ZEST_Sealed cuts gate codes here).
		 *
		 * @param array  $allowed The fields written.
		 * @param string $kind    estimate | invoice
		 * @param string $id      The document's id.
		 */
		$allowed = (array) apply_filters( 'zest_billing_outgoing', $allowed, $kind, $id );
		if ( self::from_away( $kind, $id ) ) {
			return ZEST_Away::put( $id, $allowed, $create_date );
		}
		$silence = false;
		$reached = false;
		$code    = 0;
		$resp    = self::ask_there( 'PUT', $path, array( $kind => $allowed ), 30, $silence, $reached, $kind, $code );
		$plain   = is_array( $resp['response']['result'][ $kind ] ?? null ) || self::says_no( $code ) || ( $code < 400 && ! empty( $resp['response']['errors'] ) );
		return $plain ? self::saved_there( $kind, $id, $resp, $code ) : self::unanswered( $kind, $id, $allowed );
	}

	/** Is this HTTP code a plain "no"? Not one that says to come again: a sign-in that ran out, too slow, too many requests, its own fault. */
	private static function says_no( int $code ): bool {
		return $code >= 400 && $code < 500 && ! in_array( $code, array( 401, 408, 429 ), true );
	}

	/** No answer to a change, or none that says anything: the document is asked whether it has it. */
	private static function unanswered( string $kind, string $id, array $sent ): array {
		$now = self::fetch_there( $kind, $id, '', 10, true );
		if ( is_array( $now['doc'] ) && ZEST_Lost_Answer::is_there( $sent, $now['doc'] ) ) {
			error_log( 'Zorderz Estimates: a change to ' . $kind . ' id ' . $id . ' got no answer, and is there.' );
			return self::saved_there( $kind, $id, array( 'response' => array( 'result' => array( $kind => $now['doc'] ) ) ) );
		}
		error_log( 'Zorderz Estimates: a change to ' . $kind . ' id ' . $id . ' got no answer (' . ( is_array( $now['doc'] ) ? 'not there so far' : $now['why'] ) . ').' );
		$no = array( 'ok' => false, 'doc' => null );
		if ( 'off' === $now['why'] ) {
			return $no + array( 'error' => __( 'The billing system is not connected, so nothing was changed.', 'zorderz' ) );
		}
		if ( 'signin' === $now['why'] ) {
			return $no + array( 'error' => __( 'The billing system refused the sign-in, so nothing was changed. An administrator can connect it again under Zorderz → Credentials.', 'zorderz' ) );
		}
		return $no + array( 'unsure' => true, 'sent' => $sent, 'error' => is_array( $now['doc'] )
			? __( 'The billing system did not answer, and the change is not there so far. Look at it again in a minute before you repeat it.', 'zorderz' )
			: __( 'The billing system did not answer, so the change may be there all the same. Open it again and look before you repeat it.', 'zorderz' ) );
	}

	/** What a write answered. $code: the HTTP code, 0 where nobody knows it. */
	private static function saved_there( string $kind, string $id, $resp, int $code = 0 ): array {
		$saved = is_array( $resp ) ? ( $resp['response']['result'][ $kind ] ?? null ) : null;
		if ( ! is_array( $saved ) ) {
			error_log( 'Zorderz Estimates: billing write refused for ' . $kind . ' id ' . $id . ( $code > 0 ? ' (HTTP ' . $code . ')' : '' ) . '.' );
			return array( 'ok' => false, 'doc' => null, 'error' => 403 === $code && is_array( $resp )
				? __( 'The billing system does not let this connection change it, so nothing was changed. An administrator can connect it again under Zorderz → Credentials, with access to estimates and invoices.', 'zorderz' )
				: ( self::says_no( $code ) ? __( 'The billing system refused this change, so nothing was changed. Look at the document there: it may be locked, or gone.', 'zorderz' )
				: __( 'The billing system did not take the change just now. Try again in a minute.', 'zorderz' ) ) );
		}
		do_action( 'zest_billing_saved', $kind, $id, $saved );
		return array( 'ok' => true, 'doc' => $saved, 'error' => '' );
	}

	/**
	 * Write these fields in the billing system itself, waiting $timeout seconds at most: as put(). $silence: set to true when
	 * it did not plainly answer (no connection, a time limit, an error of its server, too many requests, a refused sign-in):
	 * then the change may be there all the same. The words were cut by whoever calls this.
	 */
	public static function put_there( string $kind, string $id, array $fields, string $create_date, int $timeout, bool &$silence ): array {
		$fields = array_intersect_key( $fields, array_flip( array( 'notes', 'terms', 'lines', 'po_number', 'create_date', 'discount_value' ) ) )
			+ ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $create_date ) ? array( 'create_date' => $create_date ) : array() );
		$reached = false;
		$code    = 0;
		$resp    = self::ask_there( 'PUT', self::path( $kind, $id ), array( $kind => $fields ), $timeout, $silence, $reached, $kind, $code );
		return self::saved_there( $kind, $id, $resp, $code );
	}

	/** One request with a time limit, and what became of it: $silence (no plain answer: one without the $want that was asked for is none), $reached (it may have arrived), $code (its HTTP code, 0 for none). */
	private static function ask_there( string $method, string $path, array $body, int $timeout, bool &$silence, bool &$reached, string $want, int &$code = 0 ) {
		$silence = false;
		$reached = false;
		$code    = 0;
		$client  = '' !== $path && ! is_callable( self::$transport ) ? ZEST_FreshBooks::client() : null;
		if ( ! $client || ! method_exists( $client, 'exchange' ) ) {
			$r       = '' !== $path ? self::call( $method, $path, $body ) : null;
			$silence = ! is_array( $r ) || ( isset( $r['response']['result'] ) && ! is_array( $r['response']['result'][ $want ] ?? null ) );
			$reached = $silence;
			return $r;
		}
		$r       = $client->exchange( $method, $path, array(), $body, $timeout );
		$json    = 'answered' === $r['stage'] ? json_decode( (string) $r['body'], true ) : null;
		$code    = (int) $r['code'];
		$plain   = is_array( $json ) && ( $code < 300 ? is_array( $json['response']['result'][ $want ] ?? null ) : self::says_no( $code ) );   // (200 with something else is no answer)
		$silence = ! $plain;
		$reached = ! $plain && ( 'answered' === $r['stage'] ? $r['code'] >= 500 || $r['code'] < 400 : 'no_answer' === $r['stage'] && 1 !== preg_match( '/cURL error [67]\b|^not sent/', (string) $r['reason'] ) );
		return $json;
	}

	/** The billing system emails the estimate. { ok, error }. */
	public static function email( string $id, string $to ): array {
		$path = self::path( 'estimate', $id );
		$to   = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::clean_email( $to ) : $to;
		if ( '' === $path || '' === $to ) {
			return array( 'ok' => false, 'error' => __( 'This estimate needs a valid customer email to send.', 'zorderz' ) );
		}
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) {
			return array( 'ok' => false, 'error' => __( 'Not available in Privacy View.', 'zorderz' ) );
		}
		if ( self::from_away( 'estimate', $id ) ) {
			return ZEST_Away::email_bill( $id, $to );
		}
		$how = '';
		return self::email_there( $id, $to, 0, $how );
	}

	/** email(), from the billing system itself. With $timeout seconds to wait, $how says why it did not: '' plainly, not_sent, or unclear (it may have gone). */
	public static function email_there( string $id, string $to, int $timeout, string &$how ): array {
		if ( class_exists( 'ZEST_Sealed' ) && ! ZEST_Sealed::scrub_before_send( 'estimate', $id ) ) {
			return array( 'ok' => false, 'error' => __( 'This estimate has an access code in the billing system that could not be taken out just now, so it was not sent. Try again in a minute.', 'zorderz' ) );
		}
		$path = self::path( 'estimate', $id );
		$mail = array( 'estimate' => array(
			'action_email'              => true,
			'email_recipients'          => array( $to ),
			'estimate_customized_email' => array(
				'subject' => '::company name:: sent you an estimate (::estimate number::)',
				'body'    => '::company name:: sent you an estimate (::estimate number::)',
			),
		) );
		if ( $timeout > 0 ) {
			$silence = false;
			$reached = false;
			$resp    = self::ask_there( 'PUT', $path, $mail, $timeout, $silence, $reached, 'estimate' );
			$how     = $silence ? ( $reached ? 'unclear' : 'not_sent' ) : '';
		} else {
			$resp = self::call( 'PUT', $path, $mail );
		}
		$est = is_array( $resp ) ? ( $resp['response']['result']['estimate'] ?? null ) : null;
		return is_array( $est ) ? array( 'ok' => true, 'error' => '', 'status' => class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::status_int( $est ) : 0 ) : array( 'ok' => false, 'error' => __( 'The billing system did not send it just now. Try again in a minute.', 'zorderz' ) );
	}

	/**
	 * One customer as the billing system has it, by its id: the record (its id is the one asked for), null when the
	 * billing system answers and there is no such customer, false when it could not be read just now.
	 *
	 * @return array|null|false
	 */
	public static function client( string $id ) {
		$acct = self::account();
		if ( ! preg_match( '/^[1-9][0-9]{0,18}$/', $id ) ) {
			return null;
		}
		if ( '' === $acct || ! self::available() ) {
			return false;
		}
		if ( class_exists( 'ZEST_Away' ) && ZEST_Away::on() ) {   // nobody waits for it again, once it was silent
			$silence = ZEST_Away::is_silent();
			$client  = $silence ? null : self::client_there( $id, ZEST_Away::ASK_S, $silence );
			if ( $silence ) {
				ZEST_Away::silent();
			}
			return $silence ? false : $client;
		}
		$resp = self::call( 'GET', '/accounting/account/' . $acct . '/users/clients/' . $id );
		if ( ! is_array( $resp ) ) {
			return false;
		}
		$client = $resp['response']['result']['client'] ?? null;
		if ( ! is_array( $client ) ) {
			return null;
		}
		$got = (string) ( $client['id'] ?? ( $client['userid'] ?? '' ) );
		return $got === $id ? $client : null;
	}

	/** What of a customer's own record may be written here. */
	const CLIENT_FIELDS = array( 'fname', 'lname', 'organization', 'email', 'mob_phone', 'p_street', 'p_street2', 'p_city', 'p_province', 'p_code' );

	/** Write these fields of one customer's record, and no other. true when the billing system has them now. */
	public static function put_client( string $id, array $fields ): bool {
		$fields = self::client_fields( $id, $fields );
		if ( ! $fields ) {
			return false;
		}
		$resp = self::call( 'PUT', '/accounting/account/' . self::account() . '/users/clients/' . $id, array( 'client' => $fields ) );
		$got  = is_array( $resp ) ? ( $resp['response']['result']['client'] ?? null ) : null;
		if ( ! is_array( $got ) ) {
			error_log( 'Zorderz Estimates: the billing system did not take a change to customer id ' . $id . '.' );
			return false;
		}
		return true;
	}

	/** One customer's record as it is there now, waiting $timeout seconds at most; null: there is none such. $silence: set to true when it did not plainly answer. */
	public static function client_there( string $id, int $timeout, bool &$silence ): ?array {
		$reached = false;
		$path    = preg_match( '/^[1-9][0-9]{0,18}$/', $id ) && '' !== self::account() && self::available() ? '/accounting/account/' . self::account() . '/users/clients/' . $id : '';
		$resp    = '' !== $path ? self::ask_there( 'GET', $path, array(), $timeout, $silence, $reached, 'client' ) : null;
		$client  = is_array( $resp ) ? ( $resp['response']['result']['client'] ?? null ) : null;
		if ( is_array( $client ) && $id !== (string) ( $client['id'] ?? ( $client['userid'] ?? '' ) ) ) {
			$silence = true;   // another record, or one that does not say whose it is: that does not mean there is none
			return null;
		}
		return is_array( $client ) ? $client : null;
	}

	/** put_client() with a time limit: the record as it is then, null when it was not taken. $silence: set to true when no plain answer came: it may be there all the same. */
	public static function put_client_there( string $id, array $fields, int $timeout, bool &$silence ): ?array {
		$reached = false;
		$silence = false;
		$fields  = self::client_fields( $id, $fields );
		$resp    = $fields ? self::ask_there( 'PUT', '/accounting/account/' . self::account() . '/users/clients/' . $id, array( 'client' => $fields ), $timeout, $silence, $reached, 'client' ) : null;
		$got     = is_array( $resp ) ? ( $resp['response']['result']['client'] ?? null ) : null;
		if ( ! is_array( $got ) ) {
			error_log( 'Zorderz Estimates: the billing system did not take a change to customer id ' . $id . '.' );
			return null;
		}
		return $got + $fields;
	}

	/** What of these fields may be written on this customer's record; empty for nothing. */
	private static function client_fields( string $id, array $fields ): array {
		$fields = array_map( 'strval', array_intersect_key( array_filter( $fields, 'is_scalar' ), array_flip( self::CLIENT_FIELDS ) ) );
		if ( ! $fields || '' === self::account() || ! preg_match( '/^[1-9][0-9]{0,18}$/', $id ) || ! self::available() ) {
			return array();
		}
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) {
			return array();
		}
		return class_exists( 'ZDZ_Sealed' ) ? array_map( static function ( $v ) { return (string) ZDZ_Sealed::cut( $v ); }, $fields ) : $fields;
	}

	/** A link a customer can open, as this billing system forms one (the only shape ever shown as a link found). */
	const CUSTOMER_LINK = '~^https://([a-z0-9-]+\.)*freshbooks\.com/#/link/[A-Za-z0-9._\~-]+$~iD';

	/** Any address at this billing system. */
	const BILLING_ADDRESS = '~^https://([a-z0-9-]+\.)*freshbooks\.com/~i';

	/**
	 * Does the billing system give an estimate a link its customer can open? Three tries on ONE estimate, in this
	 * order: the estimate's own customer-view link, its share address, then the billing system's share-link request.
	 * The last one may mark the estimate sent, so the whole check runs only on a test customer's estimate
	 * (ZEST_Terms_Note::is_test_doc()): any other customer is refused before it is asked. Nothing is stored, and the
	 * log gets a reason code only, never a link.
	 *
	 * why: bad_number | unread | not_found | not_test. Each try: { label, form, customer_link, link }, where form is
	 * none | customer_link | billing_address | bare, and link is filled only for a customer link.
	 *
	 * @return array{ok:bool,why:string,number:string,status:string,probes:array<int,array{label:string,form:string,customer_link:bool,link:string}>}
	 */
	public static function probe_customer_link( string $number ): array {
		$out    = array( 'ok' => false, 'why' => '', 'number' => '', 'status' => '', 'probes' => array() );
		$number = ltrim( trim( $number ), '0' );
		if ( '' === $number || ! ctype_digit( $number ) || strlen( $number ) > 9 ) {
			$out['why'] = 'bad_number';
			return $out;
		}
		$found = self::find_by_number( 'estimate', $number );
		if ( false === $found ) {
			$out['why'] = 'unread';
			return $out;
		}
		$id  = is_array( $found ) ? (string) ( $found['id'] ?? ( $found['estimateid'] ?? '' ) ) : '';
		$doc = '' !== $id ? self::read( 'estimate', $id ) : null;
		// The read by id must be the same document the search named.
		if ( ! is_array( $doc ) || ! ZDZ_Doc_Number::same( $doc['estimate_number'] ?? '', $number ) ) {
			$out['why'] = 'not_found';
			return $out;
		}
		if ( ! class_exists( 'ZEST_Terms_Note' ) || ! ZEST_Terms_Note::is_test_doc( $doc ) ) {
			$out['why'] = 'not_test';   // only a test customer's estimate: the third try may mark it sent
			error_log( 'Zorderz Estimates: estimate link test: not_test' );
			return $out;
		}
		$out['number'] = ZDZ_Doc_Number::bare( $doc['estimate_number'] ?? $number );
		$out['status'] = substr( (string) preg_replace( '/[^a-z0-9_ -]/i', '', (string) ( $doc['v3_status'] ?? ( $doc['ui_status'] ?? ( $doc['status'] ?? '' ) ) ) ), 0, 20 );
		$tries         = array(
			array( 'links.client_view', is_array( $doc['links'] ?? null ) ? ( $doc['links']['client_view'] ?? '' ) : '' ),
			array( 'share_url', $doc['share_url'] ?? '' ),
		);
		$resp  = self::call( 'GET', self::path( 'estimate', $id ) . '/share_link?share_method=share_link' );
		$share = '';
		if ( is_array( $resp ) ) {
			$inner = $resp['response']['result']['share_link'] ?? null;
			foreach ( array( is_array( $inner ) ? ( $inner['share_link'] ?? null ) : null, $inner, $resp['share_link'] ?? null ) as $c ) {
				if ( is_string( $c ) && '' !== $c ) {
					$share = $c;
					break;
				}
			}
		}
		$tries[] = array( 'share_link' . ( is_array( $resp ) ? '' : ' (no answer)' ), $share );
		$any     = false;
		foreach ( $tries as $t ) {
			$v    = is_string( $t[1] ) ? trim( $t[1] ) : '';
			$cust = (bool) preg_match( self::CUSTOMER_LINK, $v );
			$form = '' === $v ? 'none' : ( $cust ? 'customer_link' : ( preg_match( self::BILLING_ADDRESS, $v ) ? 'billing_address' : 'bare' ) );
			$any  = $any || $cust;
			$out['probes'][] = array( 'label' => $t[0], 'form' => $form, 'customer_link' => $cust, 'link' => $cust ? $v : '' );
		}
		error_log( 'Zorderz Estimates: estimate link test: ' . ( $any ? 'found' : 'none' ) );   // a reason code, never the link
		$out['ok'] = true;
		return $out;
	}

	/** Lines as read, reduced to the fields a write may carry (each line's words, quantity, price, and all there is of its taxes). */
	public static function writable_lines( array $lines ): array {
		$keep = array_flip( array_merge( array( 'name', 'description', 'qty', 'unit_cost' ), ZEST_FreshBooks::LINE_KEEP ) );
		$out  = array();
		foreach ( $lines as $l ) {
			if ( is_array( $l ) ) {
				$out[] = array_intersect_key( $l, $keep );
			}
		}
		return $out;
	}

	/**
	 * The lines with the location line's codes replaced by $codes (a billing-shape line whose name is "Location ...").
	 * null when there is no location line, or more than one, or the document conventions are not there.
	 */
	public static function set_location_codes( array $lines, array $codes ): ?array {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			return null;
		}
		$at = array();
		foreach ( $lines as $k => $l ) {
			if ( is_array( $l ) && preg_match( '/^\s*(?:property\s+)?location\b/i', (string) ( $l['name'] ?? '' ) ) ) {
				$at[] = $k;
			}
		}
		if ( 1 !== count( $at ) ) {
			return null;
		}
		$k    = $at[0];
		$desc = (string) ( $lines[ $k ]['description'] ?? '' );
		$p    = ZDZ_Doc_Conventions::parse_location_line( $desc );
		$new  = ZDZ_Doc_Conventions::build_location_line( (string) $p['locality'], array_values( $codes ), (string) $p['note'] );
		if ( '' === trim( $new ) ) {
			return null;
		}
		$lines[ $k ]['description'] = $new;
		return $lines;
	}
}
