<?php
/**
 * ZL_FreshBooks: FreshBooks, as Leads uses it: the paid invoices of a period, a customer's address, and the sign-in.
 *
 * The sign-in is OAuth 2.0; which account the invoices are in is asked once, after it. An access token lasts about half a
 * day: when one is refused, the platform's ZDZ_Token_Service gets the next one, for every app at once.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class ZL_FreshBooks {

	private $client_id;
	private $client_secret;
	private $account_id;
	private $access_token;

	const AUTH_URL  = 'https://auth.freshbooks.com/service/auth/oauth/authorize';
	const TOKEN_URL = 'https://api.freshbooks.com/auth/oauth/token';
	const API_BASE  = 'https://api.freshbooks.com';

	/**
	 * @param string $client_id     FreshBooks Client ID.
	 * @param string $client_secret FreshBooks Client Secret.
	 * @param string $account_id    FreshBooks Account ID ('' until discover_account_id()).
	 */
	public function __construct( $client_id, $client_secret, $account_id = '' ) {
		$this->client_id     = $client_id;
		$this->client_secret = $client_secret;
		$this->account_id    = $account_id;
		$this->access_token  = null;
	}

	/** Where the administrator is sent to sign in. $state comes back with them and is checked (ZL_OAuth_State). */
	public function get_auth_url( $state = '' ) {
		// ZL_Admin::handle_oauth_callback() listens here; the address must also be registered with the FreshBooks app.
		$redirect_uri = admin_url( 'admin.php?page=zl-callback' );
		$params       = array(
			'client_id'     => $this->client_id,
			'response_type' => 'code',
			'redirect_uri'  => rawurlencode( $redirect_uri ),
		);
		if ( '' !== (string) $state ) {
			$params['state'] = rawurlencode( (string) $state ); // checked by ZL_OAuth_State::verify() on the callback
		}

		return add_query_arg( $params, self::AUTH_URL );
	}

	/**
	 * Which account this sign-in reaches, from the person's own FreshBooks profile. Asked once, right after the sign-in.
	 *
	 * @throws Exception When there is none, or FreshBooks does not say.
	 */
	public function discover_account_id() {
		if ( ! empty( $this->account_id ) ) {
			return $this->account_id;
		}

		$response = wp_remote_get(
			self::API_BASE . '/auth/api/v1/users/me',
			array(
				'headers' => $this->_headers(),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( 'FreshBooks auto-detect request failed: ' . $response->get_error_message() );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			throw new Exception( "Could not auto-detect your FreshBooks Account ID. API returned status {$status_code}." );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$resp = isset( $data['response'] ) ? $data['response'] : array();

		// FreshBooks data structure for users can vary based on account type (business vs individual)
		$memberships = isset( $resp['business_memberships'] ) ? $resp['business_memberships'] : array();

		if ( empty( $memberships ) ) {
			// Fallback for older/different account structures
			$roles = isset( $resp['roles'] ) ? $resp['roles'] : array();
			if ( ! empty( $roles ) ) {
				$this->account_id = isset( $roles[0]['accountid'] ) ? (string) $roles[0]['accountid'] : '';
			}
			if ( empty( $this->account_id ) ) {
				throw new Exception( 'Could not find a business account linked to your FreshBooks login. Check your FreshBooks account.' );
			}
		} else {
			// Standard business membership extraction
			$biz              = isset( $memberships[0]['business'] ) ? $memberships[0]['business'] : array();
			$this->account_id = isset( $biz['account_id'] ) ? (string) $biz['account_id'] : ( isset( $biz['id'] ) ? (string) $biz['id'] : '' );
		}

		if ( empty( $this->account_id ) ) {
			throw new Exception( 'Could not determine your FreshBooks Account ID.' );
		}

		return $this->account_id;
	}

	/** The billing system's numbers for a paid invoice: paid, and collected by itself from a saved card. */
	public static function paid_codes() {
		return defined( 'ZDZ_Compensation::PAID_STATUS_CODES' ) ? ZDZ_Compensation::PAID_STATUS_CODES : array( 4, 5 );
	}

	/**
	 * The rows of a list asked for by status. The first list is taken as it comes; of a further one only the rows
	 * that carry the status asked for, so a filter the billing system did not apply can never let another invoice in.
	 */
	private static function of_status( array $rows, $status ) {
		$codes = self::paid_codes();
		if ( (int) $status === (int) $codes[0] ) {
			return $rows;
		}
		return array_values( array_filter( $rows, function ( $inv ) use ( $status ) {
			return is_array( $inv ) && ( (int) ( $inv['status'] ?? 0 ) === (int) $status
				|| ( method_exists( 'ZDZ_Compensation', 'pay_word' ) && in_array( strtolower( trim( (string) ( $inv['v3_status'] ?? '' ) ) ), ZDZ_Compensation::AUTOPAID_WORDS, true ) ) );
		} ) );
	}

	/** Each invoice once, by its id: one that came in both lists is not counted twice. */
	private static function each_once( array $rows ) {
		$seen = array();
		$out  = array();
		foreach ( $rows as $inv ) {
			$id = is_array( $inv ) ? (int) ( $inv['invoiceid'] ?? $inv['id'] ?? 0 ) : 0;
			if ( $id > 0 && isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = $inv;
		}
		return $out;
	}

	/**
	 * One page of the paid invoices of a period: one request, so that a long period is read in many short ones.
	 *
	 * @param int $days     Number of days to look back.
	 * @param int $page     Page number (1-based).
	 * @param int $per_page Invoices per page (default 100).
	 * @return array {
	 *     @type array $invoices    Verified paid invoices for this page.
	 *     @type int   $page        Current page number.
	 *     @type int   $total_pages Total number of pages.
	 *     @type int   $total       Total number of invoices across all pages.
	 * }
	 * @throws Exception If the API request fails.
	 */
	public function get_paid_invoices_page( $days = 30, $page = 1, $per_page = 100, $skip_lines = false ) {
		$date_min  = ZL_Choices::since( $days );
		$diag_info = array();
		$result    = $this->_fetch_invoice_page_raw( $date_min, $page, $per_page, ! $skip_lines, $diag_info );
		$without   = (bool) $skip_lines;

		// FreshBooks may answer "no invoices" to a request that asks for their lines, though it has some. So an empty first
		// page is asked for once more without the lines: such a search finds customers, and cannot filter by product.
		if ( ! $skip_lines && 1 === (int) $page && 0 === (int) $result['total'] ) {
			$second = $this->_fetch_invoice_page_raw( $date_min, $page, $per_page, false, $diag_info );
			if ( $second['total'] > 0 ) {
				$result  = $second;
				$without = true;
			}
			error_log( 'Zorderz Leads: no paid invoices since ' . $date_min . ' with their lines; without them ' . (int) $second['total'] . '. Account ' . ( $this->account_id ? $this->account_id : '(none)' ) . ', ' . wp_json_encode( $diag_info ) );
		}

		$result['_without_lines'] = $without;
		$result['_diag_info']     = $diag_info;
		return $result;
	}

	/** Seconds the question for invoices paid by a saved card may take. It is asked once: a search goes on without its answer. */
	const EXTRA_S = 10;

	/**
	 * One page over every status that means paid.
	 *
	 * The first status is the list itself; without it the search stops. The others (invoices collected from a saved card)
	 * are few and are an extra question: one try, EXTRA_S, and when it is not answered the page is what it is without them.
	 * They stand in front of the page, because a large search looks up its first customers only.
	 *
	 * @param string $date_min      Minimum date (Y-m-d).
	 * @param int    $page          Page number.
	 * @param int    $per_page      Results per page.
	 * @param bool   $include_lines Whether to ask for the invoices' lines too.
	 * @param array  &$diag_info    What was answered, for the log and the dashboard.
	 * @return array { invoices, page, total_pages, total }
	 * @throws Exception When FreshBooks does not answer.
	 */
	private function _fetch_invoice_page_raw( $date_min, $page, $per_page, $include_lines, &$diag_info ) {
		$codes = self::paid_codes();
		$out   = $this->_fetch_status_page_raw( (int) array_shift( $codes ), $date_min, $page, $per_page, $include_lines, $diag_info );
		foreach ( $codes as $status ) {
			// The same page of the next list, unless page 1 already said that list is shorter.
			$memo  = 'zl_paid_pages_' . md5( $this->account_id . '|' . $status . '|' . $date_min . '|' . $per_page );
			$pages = (int) get_transient( $memo );
			if ( $page > 1 && $pages > 0 && $page > $pages ) {
				$out['total_pages'] = max( $out['total_pages'], $pages );
				continue;
			}
			$aside = array();
			try {
				$more = $this->_fetch_status_page_raw( (int) $status, $date_min, $page, $per_page, $include_lines, $aside, 1, self::EXTRA_S );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Leads: invoices paid by a saved card could not be asked for (page ' . (int) $page . '), so this search goes on without them: ' . $e->getMessage() );
				set_transient( $memo, 1, HOUR_IN_SECONDS );   // nor for the pages after this one
				continue;
			}
			if ( $more['total'] > 0 && $more['rows'] > 0 && $more['kept'] === 0 ) {
				$more['total_pages'] = 1;   // the filter was not applied: this is the first list over again
				$more['total']       = 0;
			}
			set_transient( $memo, max( 1, (int) $more['total_pages'] ), HOUR_IN_SECONDS );
			$out['invoices']    = self::each_once( array_merge( $more['invoices'], $out['invoices'] ) );
			$out['total_pages'] = max( $out['total_pages'], (int) $more['total_pages'] );
			$out['total']      += (int) $more['total'];
		}
		unset( $out['rows'], $out['kept'] );
		return $out;
	}

	/**
	 * One page of one status's list, with the retries. Beside get_paid_invoices_page()'s shape: rows (as they came) and
	 * kept (those that carry the status).
	 *
	 * @param int $max_retries Tries at most.
	 * @param int $seconds     The longest one of them may take (a full page with its lines is large).
	 */
	private function _fetch_status_page_raw( $status, $date_min, $page, $per_page, $include_lines, &$diag_info, $max_retries = 3, $seconds = 45 ) {
		$query_args = array(
			'search[status]'   => $status,
			'search[date_min]' => $date_min,
			'page'             => $page,
			'per_page'         => $per_page,
		);
		if ( $include_lines ) {
			$query_args['include[]'] = 'lines';
		}

		$url = self::API_BASE . "/accounting/account/{$this->account_id}/invoices/invoices";
		$url = add_query_arg( $query_args, $url );

		$tag = $include_lines ? 'with lines' : 'without lines';

		// Retry with exponential backoff for transient server errors
		$delay          = 3; // Initial retry delay in seconds
		$last_exception = null;

		for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'headers' => $this->_headers(),
					'timeout' => $seconds,
				)
			);

			// Connection-level error (DNS failure, cURL timeout) — retry
			if ( is_wp_error( $response ) ) {
				$last_exception = new Exception( 'FreshBooks invoice fetch request failed: ' . $response->get_error_message() );
				if ( $attempt < $max_retries ) {
					error_log( "Zorderz Leads: FreshBooks, {$tag}: Connection error on page {$page} attempt {$attempt}, retrying in {$delay}s..." );
					sleep( $delay );
					$delay *= 2;
					continue;
				}
				throw $last_exception;
			}

			$status_code = wp_remote_retrieve_response_code( $response );
			$body_json   = wp_remote_retrieve_body( $response );

			// Page 1: the status and the size of the answer, for the log and the dashboard. Never the answer itself:
			// it holds customers' names.
			if ( 1 === (int) $page && 1 === $attempt ) {
				$diag_info[ $tag ] = array( 'http' => (int) $status_code, 'bytes' => strlen( (string) $body_json ) );
			}

			$data = json_decode( (string) $body_json, true );
			$ours = is_array( $data['response']['result']['invoices'] ?? null );   // a web page with status 200, or half an answer, is not a list, and not "no invoices"

			// Server errors (500, 502, 503, 504), and a page that is not FreshBooks' own: retry with backoff
			if ( ( in_array( (int) $status_code, array( 500, 502, 503, 504 ), true ) || ( 200 === (int) $status_code && ! $ours ) ) && $attempt < $max_retries ) {
				error_log( "Zorderz Leads: FreshBooks, {$tag}: HTTP {$status_code}" . ( 200 === (int) $status_code ? ' without a list' : '' ) . " on page {$page} attempt {$attempt}/{$max_retries}, retrying in {$delay}s..." );
				$last_exception = new Exception( self::failed_words( (int) $status_code, $data, (string) $body_json ) );
				sleep( $delay );
				$delay *= 2;
				continue;
			}

			// Auto-refresh on 401 Unauthorized (expired token)
			if ( 401 === (int) $status_code ) {
				error_log( "Zorderz Leads: FreshBooks, {$tag}: 401 Unauthorized on page {$page}, the sign-in is renewed" );
				if ( $this->refresh_access_token() ) {
					error_log( "Zorderz Leads: FreshBooks, {$tag}: Token refreshed, retrying page {$page}..." );
					// Re-enter the loop with the fresh token. `continue` in this for-loop still
					// counts the attempt, so a token that keeps 401ing stops at $max_retries.
					continue;
				}
				throw new Exception( 'The FreshBooks sign-in has expired and could not be renewed. Connect FreshBooks again on the Leads settings page.' );
			}

			// Non-200, non-retryable error, or still no list
			if ( 200 !== (int) $status_code || ! $ours ) {
				throw new Exception( self::failed_words( (int) $status_code, $data, (string) $body_json ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: numbers only, for the log and the search's own line, which the page shows as text.
			}

			// Success — break out of retry loop
			break;
		}

		// Exhausted all retries
		if ( ! isset( $status_code ) || 200 !== (int) $status_code ) {
			throw $last_exception ?: new Exception( 'FreshBooks API failed after ' . $max_retries . ' retries on page ' . $page );
		}

		$result = $data['response']['result'];

		$page_invoices = ! empty( $result['invoices'] ) ? $result['invoices'] : array();
		$total_pages   = isset( $result['pages'] ) ? (int) $result['pages'] : 1;
		$total         = isset( $result['total'] )  ? (int) $result['total']  : count( $page_invoices );

		// A paid invoice may still owe a cent of rounding; more than that is not paid
		$verified      = array();
		$rows          = count( $page_invoices );
		$page_invoices = self::of_status( $page_invoices, $status );
		foreach ( $page_invoices as $inv ) {
			$outstanding = $this->safe_amount( isset( $inv['outstanding'] ) ? $inv['outstanding'] : array() );
			if ( $outstanding > 0.01 ) {
				continue;
			}
			$verified[] = $inv;
		}

		return array(
			'invoices'    => $verified,
			'page'        => $page,
			'total_pages' => $total_pages,
			'total'       => $total,
			'rows'        => $rows,
			'kept'        => count( $page_invoices ),
		);
	}

	/**
	 * What went wrong with the invoice list: the status, FreshBooks' number for the error, and how much came. Never the
	 * answer itself: it is a customer's invoice, and this sentence goes to the log and to the page.
	 */
	private static function failed_words( int $status, $data, string $body ): string {
		$errors = is_array( $data ) ? ( $data['response']['errors'] ?? null ) : null;
		$n      = is_array( $errors ) && is_array( $errors[0] ?? null ) ? ( $errors[0]['errno'] ?? null ) : null;
		return 'FreshBooks invoice fetch failed (HTTP ' . $status . ( is_numeric( $n ) ? ', error ' . (int) $n : '' ) . ( 200 === $status ? ', but no list' : '' ) . ', ' . strlen( $body ) . ' bytes)';
	}

	/** One customer: name, phones, email and billing address; null when there is none or FreshBooks does not answer. */
	public function get_client( $customerid ) {
		$url = self::API_BASE . "/accounting/account/{$this->account_id}/users/clients/{$customerid}";

		$response = wp_remote_get(
			$url,
			array(
				'headers' => $this->_headers(),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return isset( $data['response']['result']['client'] ) ? $data['response']['result']['client'] : null;
	}

	/** Every request's headers. */
	private function _headers() {
		return array(
			'Authorization' => "Bearer {$this->access_token}",
			'Content-Type'  => 'application/json',
		);
	}

	/** An amount as FreshBooks sends one, a number or { amount, code }, as a number. */
	private function safe_amount( $amount_obj ) {
		if ( is_array( $amount_obj ) && isset( $amount_obj['amount'] ) ) {
			return (float) $amount_obj['amount'];
		}
		return (float) $amount_obj;
	}

	/** The token this client asks with. */
	public function set_access_token( $token ) {
		$this->access_token = $token;
	}

	/**
	 * A new access token, from the platform's one refresher (ZDZ_Token_Service). A FreshBooks refresh token works once: an
	 * app that used it on its own would cut every other one off, so Leads never asks for a token itself.
	 */
	public function refresh_access_token() {
		$token = class_exists( 'ZDZ_Token_Service' ) ? (string) ZDZ_Token_Service::refresh( array(
			'client_id'     => (string) $this->client_id,
			'client_secret' => (string) $this->client_secret,
			'refresh_token' => (string) get_option( 'zl_fb_refresh_token', '' ),
			'redirect_uris' => array( admin_url( 'admin.php?page=zl-callback' ) ),
		) ) : '';
		if ( '' === $token ) {
			error_log( 'Zorderz Leads: the FreshBooks sign-in could not be renewed.' );
			return false;
		}
		$this->access_token = $token;
		return true;
	}
}
