<?php
/**
 * Zorderz Prep: what Prep reads from the billing system, through the site's one client for it (ZDZ_Core_Freshbooks).
 *
 * A job looked up by number or name, the approved estimates and the recent invoices that are prep work
 * (ZPREP_Settings::job_in_queue()), and the sync: moving a job's CRM lead to the cut stage once its estimate is approved
 * (off until the business switches it on).
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Billing {

	/** Does an approval in billing move the job's lead to the cut stage? 'yes' or 'no' (Prep settings). */
	const SYNC_OPT = 'zprep_billing_ground_truth';

	public static function sync_on(): bool {
		return 'yes' === get_option( self::SYNC_OPT, 'no' );
	}

	/** @var object|null Shared billing client or null when unconfigured. */
	private $core;
	private string $last_error = '';

	/** @var array<string,bool> each list read in this request (by its cache key): did the billing system answer for it? */
	private static array $answered = array();

	/** Did the billing system answer for every list read in this request? An empty list it did not answer for is not "nothing there". */
	public static function lists_answered(): bool {
		return ! in_array( false, self::$answered, true );
	}

	/** @var bool were there more recent invoices than one read holds? */
	private static bool $cut_short = false;

	/** Were there more recent invoices than one read holds? The newest are kept: an older one is missing from the list. */
	public static function invoices_cut_short(): bool {
		return self::$cut_short;
	}

	/** @var bool is this request to ask the billing system again, whatever was kept? */
	private static bool $fresh = false;

	/** Leave out what was kept a moment ago: the lists of this request are asked for again, each once. */
	public static function ask_again(): void {
		self::$fresh = true;
	}

	/** @var int[] when the lists of this request were read from the billing system (unix). */
	private static array $read_at = array();

	/** When the lists shown were read from the billing system (the oldest of them, unix); 0: none was read. */
	public static function read_at(): int {
		return self::$read_at ? min( self::$read_at ) : 0;
	}

	/** A list kept a moment ago, or null. */
	private static function kept_list( string $key ): ?array {
		if ( self::$fresh && ! isset( self::$answered[ $key ] ) ) {
			return null;
		}
		$hit = get_transient( $key );
		if ( ! is_array( $hit ) ) {
			return null;
		}
		$at = (int) get_transient( $key . '_at' );
		if ( $at > 0 ) {
			self::$read_at[ $key ] = $at;
		}
		self::$answered[ $key ] = false === get_transient( $key . '_err' );
		return $hit;
	}

	/** Keep a list for a minute, with whether the billing system answered for the whole of it. */
	private static function keep_list( string $key, array $list, bool $answered ): void {
		self::$answered[ $key ] = $answered;
		self::$read_at[ $key ]  = time();
		set_transient( $key, $list, MINUTE_IN_SECONDS );
		set_transient( $key . '_at', time(), MINUTE_IN_SECONDS );
		if ( $answered ) {
			delete_transient( $key . '_err' );
		} else {
			set_transient( $key . '_err', 1, MINUTE_IN_SECONDS );
		}
	}

	/** Is this an answer to a list, rather than the billing system's word that something went wrong? */
	private static function is_list( $resp ): bool {
		return is_array( $resp ) && is_array( $resp['response']['result'] ?? null );
	}

	/** While jobs are checked against billing, a document's row also carries how many pieces its lines name, of which kind. */
	private static function counting(): bool {
		return class_exists( 'ZPREP_Match' ) && ZPREP_Match::on();
	}
	private static function pieces_of( array $doc ): array {
		return self::counting() ? array( 'pieces' => ZPREP_Match::tally_lines( (array) ( $doc['lines'] ?? array() ) ) ) : array();
	}

	/** What a document's lines say of the material: the colour they name ({ color, all }), and how much of it was sold (ZPREP_Queue::sold_area()). */
	private static function material_of( array $doc ): array {
		$lines = (array) ( $doc['lines'] ?? array() );
		return class_exists( 'ZPREP_Colors' ) && class_exists( 'ZPREP_Queue' ) ? array( 'says_color' => ZPREP_Colors::in_lines( $lines ), 'sold' => ZPREP_Queue::sold_area( $lines ) ) : array();
	}

	public function __construct() {
		$this->core = ZPREP_Settings::billing();
	}

	public function is_ready(): bool {
		return null !== $this->core;
	}

	public function get_last_error(): string {
		return $this->last_error;
	}

	/**
	 * One read from the billing system, through the shared client's api_request(). The brackets of
	 * a search key stay as they are: a coded "include[]" is ignored by some proxies on the way.
	 */
	private function get( string $path, array $params = array() ): ?array {
		if ( ! $this->core ) {
			return null;
		}
		$acct = $this->account_id();
		if ( '' === $acct ) {
			return null;
		}
		$endpoint = "/accounting/account/{$acct}{$path}";
		if ( ! empty( $params ) ) {
			$parts = array();
			foreach ( $params as $k => $v ) {
				$parts[] = $k . '=' . rawurlencode( (string) $v );
			}
			$endpoint .= '?' . implode( '&', $parts );
		}
		$resp = $this->core->api_request( 'GET', $endpoint );
		$this->last_error = is_array( $resp ) ? '' : __( 'The billing system did not answer.', 'zorderz' );
		return is_array( $resp ) ? $resp : null;
	}

	private function account_id(): string {
		if ( class_exists( 'ZDZ_Core_Settings' ) ) {
			return (string) ZDZ_Core_Settings::get_fb_account_id();
		}
		return '';
	}

	/* ================================================================
	 * LOOKUP (fallback when the CRM has no lead)
	 * ================================================================ */

	public function search( string $query ): array {
		if ( ! $this->is_ready() ) {
			return array( 'status' => 'not_configured', 'message' => __( 'Billing is not configured.', 'zorderz' ), 'matches' => array() );
		}
		$query = trim( $query );
		if ( '' === $query ) {
			return array( 'status' => 'error', 'message' => __( 'Please enter something to search.', 'zorderz' ), 'matches' => array() );
		}

		$matches     = array();
		$digits_only = preg_replace( '/\D/', '', $query );
		$has_letters = (bool) preg_match( '/[a-zA-Z]/', $query );

		if ( '' !== $digits_only && strlen( $digits_only ) >= 3 && ! $has_letters && strlen( $digits_only ) < 10 ) {
			$matches = $this->search_by_estimate_number( $digits_only );
		} elseif ( $has_letters ) {
			$matches = $this->search_by_name( $query );
		}

		// QUEUE gate: keep only jobs that qualify.
		$in_queue = array_values(
			array_filter(
				$matches,
				function ( $m ) {
					return ZPREP_Settings::job_in_queue( (string) ( $m['reference'] ?? '' ), (string) ( $m['customer_name'] ?? '' ) );
				}
			)
		);

		if ( empty( $in_queue ) ) {
			if ( '' !== $this->last_error ) {
				return array( 'status' => 'error', 'message' => $this->last_error, 'matches' => array() );
			}
			return array( 'status' => 'not_found', 'message' => __( 'No matching billing records found for the queue.', 'zorderz' ), 'matches' => array() );
		}
		return array( 'status' => 'ok', 'message' => '', 'matches' => $in_queue );
	}

	private function search_by_estimate_number( string $number ): array {
		$resp = $this->get( '/estimates/estimates', array( 'search[estimate_number]' => $number, 'include[]' => 'lines', 'per_page' => 5 ) );
		$out  = array();
		foreach ( $resp['response']['result']['estimates'] ?? array() as $est ) {
			$out[] = $this->normalize_estimate( $est );
		}
		return $out;
	}

	private function search_by_name( string $query ): array {
		$parts = preg_split( '/\s+/', trim( $query ), 2 );
		$last  = $parts[1] ?? $parts[0] ?? '';
		$resp  = $this->get( '/users/clients', array( 'search[lname_like]' => $last, 'per_page' => 15 ) );
		$out   = array();
		foreach ( $resp['response']['result']['clients'] ?? array() as $c ) {
			$cid = $c['id'] ?? null;
			if ( ! $cid ) {
				continue;
			}
			$er = $this->get( '/estimates/estimates', array( 'search[customerid]' => $cid, 'include[]' => 'lines', 'per_page' => 10 ) );
			foreach ( $er['response']['result']['estimates'] ?? array() as $est ) {
				$out[] = $this->normalize_estimate( $est, $c );
			}
		}
		return $out;
	}

	public function get_client( $client_id ): ?array {
		if ( ! $this->is_ready() || ! $client_id ) {
			return null;
		}
		$resp   = $this->get( "/users/clients/{$client_id}" );
		$client = $resp['response']['result']['client'] ?? null;
		if ( ! $client ) {
			return null;
		}
		return array(
			'id'    => $client['id'] ?? '',
			'name'  => trim( ( $client['fname'] ?? '' ) . ' ' . ( $client['lname'] ?? '' ) ),
			'email' => $client['email'] ?? '',
			'phone' => $client['home_phone'] ?? $client['mob_phone'] ?? $client['bus_phone'] ?? '',
		);
	}

	/* ================================================================
	 * APPROVED ESTIMATES
	 * ================================================================ */

	/**
	 * Approved estimates in the queue, straight from billing. statusid 5 = accepted,
	 * 6 = invoiced. Bucketed 'ready' (approved; no sent invoice yet) or 'billed'.
	 *
	 * @return array[]
	 */
	public function list_approved_queue_estimates( int $days = 60 ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$cache_key = 'zprep_billing_approved3_' . max( 7, $days ) . ( self::counting() ? '_p' : '' );
		$cached    = self::kept_list( $cache_key );
		if ( null !== $cached ) {
			return $cached;
		}

		$date_min = gmdate( 'Y-m-d', time() - ( max( 7, $days ) * DAY_IN_SECONDS ) );
		$out      = array();
		$query    = array( 'search[date_min]' => $date_min, 'include[0]' => 'invoices', 'include[1]' => 'lines', 'per_page' => 100 );
		$resp     = $this->get( '/estimates/estimates', $query );
		$answered = self::is_list( $resp );
		$ests     = $resp['response']['result']['estimates'] ?? array();
		$pages    = $days > 60 ? min( 3, (int) ( $resp['response']['result']['pages'] ?? 1 ) ) : 1; // a longer look back is read page by page
		for ( $page = 2; $page <= $pages && $answered; $page++ ) {
			$resp     = $this->get( '/estimates/estimates', $query + array( 'page' => $page ) );
			$answered = self::is_list( $resp );
			$ests     = array_merge( $ests, $resp['response']['result']['estimates'] ?? array() );
		}

		foreach ( $ests as $est ) {
			$ui = strtolower( (string) ( $est['ui_status'] ?? '' ) );
			if ( 'accepted' !== $ui && 'invoiced' !== $ui ) {
				continue;
			}
			if ( ! ZPREP_Settings::job_in_queue( (string) ( $est['po_number'] ?? '' ), '' ) ) {
				continue;
			}
			$bucket       = ( 'invoiced' === $ui ) ? 'billed' : 'ready';
			$inv_statuses = array();
			foreach ( (array) ( $est['invoices'] ?? array() ) as $li ) {
				$vs = strtolower( (string) ( $li['v3_status'] ?? $li['ui_status'] ?? '' ) );
				if ( '' !== $vs ) {
					$inv_statuses[] = $vs;
				}
				if ( ZPREP_Billing_Chain::is_paid_word( $vs ) || in_array( $vs, array( 'partial', 'deposit-paid', 'deposit-partial' ), true ) ) {
					$bucket = 'billed'; // and the other invoices are still read: a job is paid in full only when every one is
				}
				if ( '' !== $vs && 'draft' !== $vs && 'created' !== $vs ) {
					$bucket = 'billed';
				}
			}
			$out[] = array(
				'estimate_number' => (string) ( $est['estimate_number'] ?? '' ),
				'estimate_id'     => (string) ( $est['id'] ?? '' ),
				'customer_name'   => $this->extract_customer_name( $est ),
				'customer_id'     => (string) ( $est['customerid'] ?? '' ),
				'ui_status'       => $ui,
				'bucket'          => $bucket,
				'reference'       => (string) ( $est['po_number'] ?? '' ),
				'created_at'      => (string) ( $est['create_date'] ?? $est['created_at'] ?? '' ),
				'updated'         => (string) ( $est['updated'] ?? '' ),
				'invoice_statuses' => $inv_statuses,
				'sched'           => self::scheduled_guess( $est ),
			) + self::pieces_of( $est ) + self::material_of( $est );
		}

		self::keep_list( $cache_key, $out, $answered );
		return $out;
	}

	/* ================================================================
	 * NORMALIZATION
	 * ================================================================ */

	private function normalize_estimate( array $est, ?array $client_hint = null ): array {
		return array(
			'type'          => 'estimate',
			'id'            => $est['id'] ?? '',
			'number'        => $est['estimate_number'] ?? '',
			'reference'     => $est['po_number'] ?? '',
			'status'        => $est['ui_status'] ?? $est['status'] ?? '',
			'created_at'    => $est['created_at'] ?? '',
			'customer_id'   => $est['customerid'] ?? ( $client_hint['id'] ?? '' ),
			'customer_name' => $this->extract_customer_name( $est, $client_hint ),
			'line_count'    => count( $est['lines'] ?? array() ),
		);
	}

	private function extract_customer_name( array $record, ?array $hint = null ): string {
		if ( $hint ) {
			return trim( ( $hint['fname'] ?? '' ) . ' ' . ( $hint['lname'] ?? '' ) );
		}
		$combo = trim( ( $record['fname'] ?? '' ) . ' ' . ( $record['lname'] ?? '' ) );
		return $combo ?: (string) ( $record['organization'] ?? '' );
	}

	/* ================================================================
	 * CRON — promote approved-estimate CRM leads to the cut stage.
	 * ================================================================ */
	public static function run_approved_sync( string $origin = 'cron' ): array {
		$out = array( 'checked' => 0, 'moved' => array(), 'skipped' => 0, 'errors' => array() );
		if ( ! self::sync_on() ) {
			return $out;
		}
		if ( '' === ZPREP_Settings::cut_stage_name() ) {
			return $out; // No stage configured -> nothing to promote to.
		}
		$fb  = new self();
		$crm = new ZPREP_Crm();
		if ( ! $fb->is_ready() || ! $crm->is_ready() ) {
			return $out;
		}
		$map = get_option( 'zprep_billing_promotions', array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		$approved = $fb->list_approved_queue_estimates( 60 );
		ZPREP_Test_Jobs::owners( array(), array_column( $approved, 'estimate_id' ) ); // one question for all of them
		foreach ( $approved as $e ) {
			if ( 'ready' !== $e['bucket'] || '' === $e['estimate_number'] ) {
				continue;
			}
			$en = $e['estimate_number'];
			++$out['checked'];
			$rec = $map[ $en ] ?? null;
			if ( is_array( $rec ) ) {
				$state = (string) ( $rec['state'] ?? '' );
				if ( 'moved' === $state || 'already' === $state ) {
					++$out['skipped'];
					continue;
				}
				if ( time() - (int) ( $rec['t'] ?? 0 ) < 6 * HOUR_IN_SECONDS ) {
					++$out['skipped'];
					continue;
				}
			}
			// A test is left alone before its customer is read: its e-mail is somebody's own, and a lead found by it could be
			// another's. It is asked about again in six hours, since the mark can be taken off; what was a test stays one until
			// Jobs plainly says that it is not.
			if ( ZPREP_Test_Jobs::is_test( 0, (string) $e['estimate_id'] ) || ( 'test' === ( $rec['state'] ?? '' ) && ! ZPREP_Test_Jobs::can_tell() ) ) {
				$map[ $en ] = array( 'state' => 'test', 't' => time() );
				++$out['skipped'];
				continue;
			}
			$cust = $e['customer_id'] ? $fb->get_client( $e['customer_id'] ) : null;
			$lead = $crm->find_lead_for_customer(
				array(
					'name'            => $e['customer_name'],
					'query'           => $en,
					'estimate_number' => $en,
					'email'           => (string) ( $cust['email'] ?? '' ),
					'phone'           => (string) ( $cust['phone'] ?? '' ),
				)
			);
			if ( ! is_array( $lead ) || empty( $lead['id'] ) ) {
				$map[ $en ] = array( 'state' => 'no_lead', 't' => time() );
				ZPREP_Settings::disposition( 'billing_no_lead', array( 'estimate' => $en, 'origin' => $origin ) );
				continue;
			}
			if ( ZPREP_Test_Jobs::is_test( (int) $lead['id'], '' ) ) { // nor is a test's lead moved, whatever estimate led to it
				$map[ $en ] = array( 'state' => 'test', 't' => time() );
				++$out['skipped'];
				continue;
			}
			$reason = sprintf(
				'[Zorderz Prep] Auto-promoted to "%s": billing estimate #%s is %s. Trigger: billing-sync/%s.',
				ZPREP_Settings::cut_stage_name(),
				$en,
				$e['ui_status'],
				$origin
			);
			$res = $crm->promote_lead_to_cut( (int) $lead['id'], $reason );
			if ( ! empty( $res['moved'] ) ) {
				$map[ $en ]     = array( 'state' => 'moved', 'lead' => (int) $lead['id'], 't' => time() );
				$out['moved'][] = $en;
			} elseif ( 'at-or-past-cut' === ( $res['skipped'] ?? '' ) ) {
				$map[ $en ] = array( 'state' => 'already', 'lead' => (int) $lead['id'], 't' => time() );
				++$out['skipped'];
			} else {
				$map[ $en ]      = array( 'state' => 'error', 't' => time() );
				$out['errors'][] = $en;
			}
		}
		update_option( 'zprep_billing_promotions', $map, false );
		return $out;
	}

	/* ================================================================
	 * RECENT INVOICES
	 * ================================================================ */

	/** A billing document's words: its notes, and the name and description of each line. */
	public static function estimate_text( array $doc ): string {
		$parts = array( (string) ( $doc['notes'] ?? '' ) );
		foreach ( (array) ( $doc['lines'] ?? array() ) as $ln ) {
			$parts[] = trim( (string) ( $ln['name'] ?? '' ) . ' ' . (string) ( $ln['description'] ?? '' ) );
		}
		return trim( implode( "\n", array_filter( $parts ) ) );
	}

	/**
	 * The scheduled date a billing document writes, as a guess envelope, or null. A date
	 * written without a year takes its year from the document (the later of its issue and
	 * update dates), not from today.
	 */
	public static function scheduled_guess( array $doc ): ?array {
		if ( ! class_exists( 'ZPREP_Install_Fallback' ) ) {
			return null;
		}
		$ref = 0;
		foreach ( array( 'updated', 'create_date', 'created_at', 'date' ) as $k ) {
			$t = strtotime( (string) ( $doc[ $k ] ?? '' ) );
			if ( $t && $t > $ref ) {
				$ref = (int) $t;
			}
		}
		return ZPREP_Install_Fallback::from_text( self::estimate_text( $doc ), $ref > 0 ? $ref : null );
	}

	/** Does the doc text carry a receipt link — i.e. the job is done (installed + receipted)? */
	public static function text_has_receipt_link( string $text ): bool {
		if ( '' === $text ) {
			return false;
		}
		return ( false !== stripos( $text, '/receipt/' ) ) || ( false !== stripos( $text, 'receipt link' ) );
	}

	/**
	 * Recent invoices that are prep work, read by themselves and not through their estimates, so
	 * a job whose estimate was never marked accepted is still found. Each says whether it carries
	 * a receipt link (the job is done) and the day it writes, if any.
	 *
	 * @return array[] { invoice_number, customer_name, customer_id, estimateid, reference,
	 *                   created_at, updated, v3_status, installed, scheduled }
	 */
	public function list_recent_queue_invoices( int $days = 90 ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$days      = (int) apply_filters( 'zprep_atc_invoice_lookback_days', max( 14, $days ) );
		$cache_key = 'zprep_fb_qinv3_' . max( 7, $days ) . ( self::counting() ? '_p' : '' );
		$cached    = self::kept_list( $cache_key );
		if ( null !== $cached ) {
			self::$cut_short = false !== get_transient( $cache_key . '_cut' );
			return $cached;
		}

		$date_min = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );
		$out = array(); $page = 1; $pages = 1; $answered = true;
		do {
			$resp = $this->get( '/invoices/invoices', array(
				'search[date_min]' => $date_min,
				'include[]'        => 'lines',
				'per_page'         => 100,
				'page'             => $page,
			) );
			$answered = self::is_list( $resp );
			if ( '' !== $this->last_error || ! is_array( $resp ) ) {
				break;
			}
			$invs  = $resp['response']['result']['invoices'] ?? array();
			$pages = max( 1, (int) ( $resp['response']['result']['pages'] ?? 1 ) );
			foreach ( $invs as $inv ) {
				$cust = trim( (string) ( $inv['fname'] ?? '' ) . ' ' . (string) ( $inv['lname'] ?? '' ) );
				if ( '' === $cust ) {
					$cust = (string) ( $inv['organization'] ?? '' );
				}
				if ( ! ZPREP_Settings::job_in_queue( (string) ( $inv['po_number'] ?? '' ), $cust ) ) {
					continue;
				}
				$text = self::estimate_text( $inv );
				$out[] = array(
					'invoice_number' => (string) ( $inv['invoice_number'] ?? $inv['invoiceid'] ?? '' ),
					'customer_name'  => $cust,
					'customer_id'    => (string) ( $inv['customerid'] ?? '' ),
					'estimateid'     => empty( $inv['estimateid'] ) ? '' : (string) $inv['estimateid'], // 0: made from no estimate. Two such invoices are two jobs
					'reference'      => (string) ( $inv['po_number'] ?? '' ),
					'created_at'     => (string) ( $inv['create_date'] ?? $inv['created_at'] ?? $inv['date'] ?? '' ),
					'updated'        => (string) ( $inv['updated'] ?? '' ),
					'v3_status'      => strtolower( (string) ( $inv['v3_status'] ?? '' ) ),
					'installed'      => self::text_has_receipt_link( $text ),
					'scheduled'      => self::scheduled_guess( $inv ),
				) + self::pieces_of( $inv ) + self::material_of( $inv );
			}
			$page++;
		} while ( $page <= min( $pages, 3 ) ); // three hundred invoices at most

		self::$cut_short = $pages > 3;
		self::$cut_short ? set_transient( $cache_key . '_cut', 1, MINUTE_IN_SECONDS ) : delete_transient( $cache_key . '_cut' );
		self::keep_list( $cache_key, $out, $answered );
		return $out;
	}
}
