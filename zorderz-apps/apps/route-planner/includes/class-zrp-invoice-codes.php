<?php
/**
 * ZRP_Invoice_Codes -- gate codes written in the business's own invoices, reviewed on the Codes tab and then brought in: gate,
 * lockbox, alarm, door and keypad codes, for homes on a private street only.
 *
 *   On the Charts hub       its `gates scan` finds the passages near a code word and seals them, in pages, to this site's key; the
 *                           hub cannot open them again. They are good for a few days.
 *   GET  codes/invoices     what is prepared, the last check, and the review queue
 *   POST codes/invoices     { mode: check | bring, page }: one page at a time, in order, from page 0. Charts (its filter
 *                           zdz_charts_gate_codes, for the administrator signed in) opens the page and reads each code. A check
 *                           changes nothing: it fills the review queue. Bring them in needs a finished check of the same
 *                           preparation; there Charts seals each code into the vault itself and hands this app vault ids, which it
 *                           files (ZRP_Codes::add_sealed). The fingerprints already on file, those seen earlier in the run and
 *                           those left out in the review are sent along, so no code is filed twice or against the review.
 *   POST codes/invoices/leave   { street: "<street key>|<ZIP>", out }: leave a street out of the review, or put it back
 *
 * The review queue holds, for each code found, its street, its kind and the invoice's date, never the code: Charts' answer has
 * none, and nothing here does. It is kept for the preparation that was checked, and only administrators read it. Once the codes
 * are in, only the streets that were left out stay in it, so they are left out the next time too until somebody puts them back.
 *
 * Of the codes brought in, a gate's opens for the walker of its street that day; an alarm, lockbox, door or keypad code is that
 * customer's own house, and opens for the administrators only (ZRP_Codes::for_walkers).
 *
 * Administrators only (zrp_user_is_admin): never the shared device, never an account in Privacy View. It is a filter and not a
 * registry verb because bringing codes in writes, and the registry runs no write from PHP.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Invoice_Codes {

	const FILTER    = 'zdz_charts_gate_codes';
	const RUN       = 'zrp_inv_run';       // transient: the run under way (1 hour)
	const CHECKED   = 'zrp_inv_checked';   // option: the last finished check { made, at, by, counts }
	const BROUGHT   = 'zrp_inv_brought';   // option: the last time codes were brought in { made, at, by, counts }
	const QUEUE     = 'zrp_inv_queue';     // option: the review queue { made, rows: { fp: { k, z, s, kind, date } }, more: [ fp ], out: [ "<street key>|<ZIP>" ] }
	const LOCK      = 'zrp_inv_lock';      // a row of the options table, inserted and never updated: one page at a time
	const STALE_S   = 600;                 // a run nobody has moved for 10 minutes may be taken over
	const LOCK_S    = 120;                 // a lock older than this is a request that died
	const MAX_QUEUE = 5000;                // codes in one review; the ones past them (`more`) are not brought in either, and wait for the next one
	const KINDS     = array( 'gate', 'lockbox', 'alarm', 'door', 'keypad' );   // the vault's own kinds

	/** The kind Charts gave a code. One that is not known here is taken for a house's own door: a gate's opens for walkers (ZRP_Codes::for_walkers). */
	public static function kind( $k ) {
		return is_string( $k ) && in_array( $k, self::KINDS, true ) ? $k : 'door';
	}

	/** This request's own value of the lock row, or ''. */
	private static $mine = '';

	public static function may() {
		return is_user_logged_in() && zrp_user_is_admin( get_current_user_id() );
	}

	public static function routes() {
		$may = array( __CLASS__, 'may' );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/codes/invoices', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_status' ), 'permission_callback' => $may ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_page' ), 'permission_callback' => $may ),
		) );
		register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . '/codes/invoices/leave', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_leave' ), 'permission_callback' => $may ) );
	}

	/** Is Charts' door here, and a hub behind it? With no hub connected there is nothing to bring in, and the page shows no card. */
	public static function available() {
		if ( ! function_exists( 'has_filter' ) || false === has_filter( self::FILTER ) ) {
			return false;
		}
		return ! class_exists( 'ZCH_Door' ) || ! method_exists( 'ZCH_Door', 'client' ) || (bool) ZCH_Door::client();
	}

	private static function err( $code, $msg, $status = 400 ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) );
	}

	/** Charts' answer for the person signed in, or a WP_Error with its own words. */
	private static function ask( array $args ) {
		$r = apply_filters( self::FILTER, null, (int) get_current_user_id(), $args );
		if ( ! is_array( $r ) || empty( $r['success'] ) || ! empty( $r['denied'] ) ) {
			$r = is_array( $r ) ? $r : array();
			return self::err( (string) ( $r['error'] ?? $r['reason'] ?? 'charts' ), (string) ( $r['message'] ?? __( 'Charts did not answer.', 'zorderz' ) ), 409 );
		}
		return $r;
	}

	private static function zero() {
		return array( 'codes' => 0, 'streets' => 0, 'known' => 0, 'left' => 0, 'more' => 0, 'lost' => 0, 'failed' => 0, 'passages' => 0, 'read' => 0, 'not_read' => 0, 'by_kind' => array_fill_keys( self::KINDS, 0 ) );
	}

	/** A record's counts, as the page shows them: whole numbers only. */
	private static function counts_out( $c ) {
		$c = is_array( $c ) ? $c : array();
		$o = array();
		foreach ( self::zero() as $k => $v ) {
			$o[ $k ] = is_array( $v ) ? array() : (int) ( $c[ $k ] ?? 0 );
		}
		foreach ( self::KINDS as $k ) {
			$o['by_kind'][ $k ] = (int) ( $c['by_kind'][ $k ] ?? 0 );
		}
		return $o;
	}

	private static function record( $opt, $made ) {
		$r = get_option( $opt );
		return is_array( $r ) && '' !== (string) $made && (string) ( $r['made'] ?? '' ) === (string) $made ? array( 'made' => (string) $r['made'], 'at' => (string) ( $r['at'] ?? '' ), 'counts' => self::counts_out( $r['counts'] ?? array() ) ) : null;
	}

	/* ------------------------------------------------------------------ the review queue */

	private static function queue() {
		$q = get_option( self::QUEUE );
		return is_array( $q ) && ! empty( $q['made'] ) && is_array( $q['rows'] ?? null )
			? array( 'made' => (string) $q['made'], 'rows' => $q['rows'], 'more' => array_values( array_filter( (array) ( $q['more'] ?? array() ), 'is_string' ) ), 'out' => array_values( array_filter( (array) ( $q['out'] ?? array() ), 'is_string' ) ) ) : null;
	}

	/** One code found, as the queue keeps it: where, what kind, when. Never the code, nor how long it is. */
	private static function row_of( array $x ) {
		return array( 'k' => (string) ( $x['street_key'] ?? '' ), 'z' => ZDZ_Postcode::zip() ? (string) ( $x['zip'] ?? '' ) : ZDZ_Postcode::kept( $x['zip'] ?? '' ), 's' => mb_substr( sanitize_text_field( (string) ( $x['street'] ?? '' ) ), 0, 120 ),
			'kind' => self::kind( $x['kind'] ?? '' ), 'date' => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $x['date'] ?? '' ) ) ? (string) $x['date'] : '' );
	}

	/** The queue as the page shows it: a row for each street, by name: { key, street, zip, codes, by_kind, newest, out }. */
	private static function queue_out( $q ) {
		$by = array();
		foreach ( $q['rows'] as $r ) {
			$k = $r['k'] . '|' . $r['z'];
			if ( ! isset( $by[ $k ] ) ) {
				$by[ $k ] = array( 'key' => $k, 'street' => '' !== $r['s'] ? $r['s'] : ucwords( $r['k'] ), 'zip' => $r['z'], 'codes' => 0, 'by_kind' => array(), 'newest' => '', 'out' => in_array( $k, $q['out'], true ) );
			}
			$by[ $k ]['codes']++;
			$by[ $k ]['by_kind'][ $r['kind'] ] = ( $by[ $k ]['by_kind'][ $r['kind'] ] ?? 0 ) + 1;
			$by[ $k ]['newest'] = max( $by[ $k ]['newest'], $r['date'] );
		}
		usort( $by, function ( $a, $b ) { return strnatcasecmp( $a['street'], $b['street'] ) ?: strcmp( $a['zip'], $b['zip'] ); } );
		return array_values( $by );
	}

	/** The rows of the streets left out in the review, by fingerprint. */
	private static function left_rows( $q ) {
		$out = array_flip( $q['out'] );
		return array_filter( $q['rows'], function ( $r ) use ( $out ) { return isset( $out[ $r['k'] . '|' . $r['z'] ] ); } );
	}

	public static function rest_leave( WP_REST_Request $req ) {
		$run = get_transient( self::RUN );
		if ( is_array( $run ) && 'bring' === ( $run['mode'] ?? '' ) && (int) ( $run['by'] ?? 0 ) !== (int) get_current_user_id() && time() - (int) ( $run['at'] ?? 0 ) < self::STALE_S ) {
			return self::err( 'busy', __( 'Another administrator is bringing these codes in just now. Try again in a few minutes.', 'zorderz' ), 409 );   // the run began with the review as it was
		}
		$q      = self::queue();
		$street = (string) $req->get_param( 'street' );
		$on     = $q ? array_filter( $q['rows'], function ( $r ) use ( $street ) { return $r['k'] . '|' . $r['z'] === $street; } ) : array();
		if ( ! $on ) {
			return self::err( 'not_there', __( 'That street is not in the review any more. Check again.', 'zorderz' ), 404 );
		}
		$q['out'] = array_values( array_diff( $q['out'], array( $street ) ) );
		if ( rest_sanitize_boolean( $req->get_param( 'out' ) ) ) {
			$q['out'][] = $street;
		}
		update_option( self::QUEUE, $q, false );
		return rest_ensure_response( array( 'queue' => self::queue_out( $q ) ) );
	}

	/* ------------------------------------------------------------------ what is prepared */

	public static function rest_status( WP_REST_Request $req ) {
		if ( ! self::available() ) {
			return rest_ensure_response( array( 'available' => false ) );
		}
		$r = self::ask( array( 'action' => 'status' ) );
		if ( is_wp_error( $r ) ) {
			if ( in_array( $r->get_error_code(), array( 'hub_off', 'hub_too_old' ), true ) ) {
				return rest_ensure_response( array( 'available' => false ) );   // the business does not use it: the card stays away
			}
			return rest_ensure_response( array( 'available' => true, 'ready' => false, 'failed' => true, 'message' => $r->get_error_message() ) );   // not read is said as not read, never as "nothing prepared"
		}
		$made = (string) ( $r['made'] ?? '' );
		$q    = self::queue();
		return rest_ensure_response( array(
			'available' => true,
			'ready'     => ! empty( $r['ready'] ),
			'expired'   => ! empty( $r['expired'] ),
			'made'      => $made,
			'expires'   => (string) ( $r['expires'] ?? '' ),
			'pages'     => (int) ( $r['pages'] ?? 0 ),
			'prepared'  => array_map( 'intval', array_filter( (array) ( $r['counts'] ?? array() ), 'is_int' ) ),   // the hub's own counts
			'checked'   => self::record( self::CHECKED, $made ),
			'brought'   => self::record( self::BROUGHT, $made ),
			'queue'     => $q && $q['made'] === $made ? self::queue_out( $q ) : array(),
			'vault'     => class_exists( 'ZDZ_Sealed' ) && ZDZ_Sealed::can_keep(),
		) );
	}

	/* ------------------------------------------------------------------ one page */

	public static function rest_page( WP_REST_Request $req ) {
		$mode = (string) $req->get_param( 'mode' );
		$page = $req->get_param( 'page' );
		if ( ! in_array( $mode, array( 'check', 'bring' ), true ) || ! is_numeric( $page ) || (int) $page < 0 || (string) (int) $page !== (string) $page ) {
			return self::err( 'bad_request', __( 'Check or bring, and which page.', 'zorderz' ) );
		}
		if ( ! self::available() ) {
			return self::err( 'no_charts', __( 'Bringing in codes from invoices needs Charts.', 'zorderz' ), 409 );
		}
		if ( 'bring' === $mode && ! ZRP_Codes::has_fp_column() ) {
			return self::err( 'not_ready', __( 'The Route Planner is still updating its tables. Try again in a minute.', 'zorderz' ), 409 );
		}
		// one page at a time, site-wide: two requests for the same page would both read the codes on file before either filed
		// anything, and both would file the same codes
		if ( ! self::lock() ) {
			return self::err( 'busy', __( 'Codes are being brought in already (another tab or administrator). Try again in a minute.', 'zorderz' ), 409 );
		}
		try {
			return self::page( $mode, (int) $page, (int) get_current_user_id() );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Take the lock: one INSERT IGNORE of its row in the options table, straight to the database (add_option reads the cache first
	 * and then updates, so two requests could both win). Exactly one request inserts the row. One left by a request that died is
	 * deleted first.
	 */
	private static function lock() {
		global $wpdb;
		$now = time();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s", self::LOCK, (string) ( $now - self::LOCK_S ) ) );
		$mine       = $now . '.' . wp_rand( 100000, 999999 );
		$n          = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $mine ) );
		self::$mine = 1 === (int) $n ? $mine : '';
		return '' !== self::$mine;
	}

	/** Let go of this request's own lock, and of no other: one that ran long may have been taken over. */
	private static function unlock() {
		global $wpdb;
		if ( '' !== self::$mine ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, self::$mine ) );
		}
		self::$mine = '';
	}

	/** A run from its first page: what is prepared, and may it start? The run, or a WP_Error. */
	private static function begin( $mode, $uid, $run ) {
		$st = self::ask( array( 'action' => 'status' ) );
		if ( is_wp_error( $st ) ) {
			return $st;
		}
		$made = (string) ( $st['made'] ?? '' );
		if ( empty( $st['ready'] ) || (int) ( $st['pages'] ?? 0 ) < 1 || '' === $made ) {
			return self::err( 'nothing', __( 'Nothing is prepared on the Charts hub. Run "gates scan" there first.', 'zorderz' ), 409 );
		}
		if ( is_array( $run ) && (int) ( $run['by'] ?? 0 ) !== $uid && time() - (int) ( $run['at'] ?? 0 ) < self::STALE_S ) {
			return self::err( 'busy', __( 'Another administrator is checking codes or bringing them in. Try again in a few minutes.', 'zorderz' ), 409 );
		}
		$q = self::queue();
		if ( 'bring' === $mode && ( ! self::record( self::CHECKED, $made ) || ! $q || $q['made'] !== $made ) ) {
			return self::err( 'check_first', __( 'Check first: it changes nothing and shows what was found. Then bring them in.', 'zorderz' ), 409 );
		}
		return array(
			'mode' => $mode, 'made' => $made, 'pages' => (int) $st['pages'], 'next' => 0, 'by' => $uid, 'at' => time(), 'seen' => array(), 'failed' => array(), 'on_file' => array(), 'streets' => array(), 'rows' => array(), 'more' => array(),
			// what the review did not let through: the streets left out, and what was past its end
			'left' => 'bring' === $mode ? array_map( 'strval', array_merge( array_keys( self::left_rows( $q ) ), $q['more'] ) ) : array(), 'counts' => self::zero(),
		);
	}

	private static function page( $mode, $page, $uid ) {
		$run = get_transient( self::RUN );
		if ( 0 === $page ) {
			$run = self::begin( $mode, $uid, $run );
			if ( is_wp_error( $run ) ) {
				return $run;
			}
		} elseif ( ! is_array( $run ) || $run['mode'] !== $mode || (int) $run['next'] !== $page || (int) ( $run['by'] ?? 0 ) !== $uid ) {
			return self::err( 'out_of_order', __( 'That run was interrupted. Start again from the first page.', 'zorderz' ), 409 );
		}
		$known = ZRP_Codes::known_fps();
		if ( null === $known ) {
			return self::err( 'read_failed', __( 'The codes on file could not be read just now, so nothing was brought in. Try again.', 'zorderz' ), 500 );
		}
		// made: Charts opens only a page of the preparation this run began with. known: already on file, counted as such. seen: met
		// earlier in this run, or left out in the review: passed over
		$r = self::ask( array( 'action' => $mode, 'page' => $page, 'made' => $run['made'], 'known' => $known, 'seen' => array_merge( array_map( 'strval', array_keys( $run['seen'] ) ), $run['left'] ) ) );
		if ( is_wp_error( $r ) ) {
			return $r;   // the run is kept: the same page may be asked again
		}
		if ( (string) ( $r['made'] ?? '' ) !== $run['made'] ) {
			delete_transient( self::RUN );
			return self::err( 'changed', __( 'The codes were prepared again on the Charts hub while this ran. Start again.', 'zorderz' ), 409 );
		}
		$c    = $run['counts'];
		$left = array_flip( $run['left'] );
		foreach ( (array) ( $r['codes'] ?? array() ) as $x ) {
			$fp = is_array( $x ) ? (string) ( $x['fp'] ?? '' ) : '';
			if ( ! preg_match( '/^[a-f0-9]{24}$/', $fp ) || isset( $run['seen'][ $fp ] ) || isset( $left[ $fp ] ) ) {
				continue;
			}
			if ( 'bring' === $mode && ! ZRP_Codes::add_sealed( $x + array( 'created_by' => $uid ) ) && ! ZRP_Codes::add_sealed( $x + array( 'created_by' => $uid ) ) ) {
				// in the vault but not filed here, after a second try: only administrators could open it, and it is on no list. The page
				// offers to bring them in again; the vault may then hold it twice
				$run['failed'][ $fp ] = 1;   // the same code on a later page is tried again
				continue;
			}
			$row                 = self::row_of( $x );
			$run['seen'][ $fp ]  = 1;
			unset( $run['failed'][ $fp ] );
			$run['streets'][ $row['k'] . '|' . $row['z'] ] = 1;
			$c['codes']++;
			$c['by_kind'][ $row['kind'] ]++;
			if ( 'check' === $mode && count( $run['rows'] ) < self::MAX_QUEUE ) {
				$run['rows'][ $fp ] = $row;
			} elseif ( 'check' === $mode ) {
				$run['more'][] = $fp;
			}
		}
		foreach ( array( 'lost', 'passages', 'read', 'not_read' ) as $k ) {
			$c[ $k ] += max( 0, (int) ( $r[ $k ] ?? 0 ) );
		}
		foreach ( (array) ( $r['on_file'] ?? array() ) as $f ) {
			if ( is_string( $f ) && preg_match( '/^[a-f0-9]{24}$/', $f ) ) {
				$run['on_file'][ $f ] = 1;   // each code once across the run
			}
		}
		$c['failed']   = count( $run['failed'] );
		$c['known']    = count( $run['on_file'] );
		$c['streets']  = count( $run['streets'] );
		$c['left']     = count( $run['left'] );
		$c['more']     = count( $run['more'] );
		$run['counts'] = $c;
		$run['next']   = $page + 1;
		$run['at']     = time();
		$done          = $run['next'] >= $run['pages'];
		if ( $done ) {
			self::finish( $run, $uid );
		} else {
			set_transient( self::RUN, $run, HOUR_IN_SECONDS );
		}
		$q = $done && 'check' === $mode ? self::queue() : null;
		return rest_ensure_response( array( 'mode' => $mode, 'page' => $page, 'pages' => $run['pages'], 'next' => $run['next'], 'done' => $done, 'counts' => self::counts_out( $c ), 'queue' => $q ? self::queue_out( $q ) : array() ) );
	}

	/**
	 * The last page is done: write down what was found or brought in. A check fills the review queue (a street left out before stays
	 * out); bringing the codes in leaves only the streets that were left out in it, unless some could not be filed.
	 */
	private static function finish( array $run, $uid ) {
		$check = 'check' === $run['mode'];
		$q     = self::queue();
		if ( $check ) {
			$q = array( 'made' => $run['made'], 'rows' => $run['rows'], 'more' => $run['more'], 'out' => $q ? array_values( array_intersect( $q['out'], array_keys( $run['streets'] ) ) ) : array() );
		} elseif ( $q && ! $run['counts']['failed'] ) {
			$q['rows'] = self::left_rows( $q );
		}
		update_option( self::QUEUE, $q, false );
		update_option( $check ? self::CHECKED : self::BROUGHT, array( 'made' => $run['made'], 'at' => gmdate( 'Y-m-d H:i:s' ), 'by' => $uid, 'counts' => $run['counts'] ), false );
		delete_transient( self::RUN );
	}
}
