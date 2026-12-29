<?php
/**
 * ZCC_REST — REST API for the Commission app.
 *
 * Every route lives under the one ZDZ_REST_NS constant, so the page and the
 * server cannot disagree about its address. Every route is logged-in only and
 * app-access gated; the sensitive ones leave the decision who may see a figure
 * to ZCC_ZANA_Bridge / ZDZ_Data_Permissions.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_REST {

	private static function ns(): string {
		return defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
	}

	public static function register_routes(): void {
		$ns = self::ns();

		register_rest_route( $ns, '/commission/calculate', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'calculate' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [
				'subject'    => [ 'type' => 'string', 'required' => false ],
				'period'     => [ 'type' => 'string', 'required' => false ],
				'date_start' => [ 'type' => 'string', 'required' => false ],
				'date_end'   => [ 'type' => 'string', 'required' => false ],
				'status'     => [ 'type' => 'string', 'required' => false ],
			],
		] );

		register_rest_route( $ns, '/commission/units', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'units' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [ 'period' => [ 'type' => 'string', 'required' => false ] ],
		] );

		register_rest_route( $ns, '/commission/pay', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'pay' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [
				'subject'    => [ 'type' => 'integer', 'required' => false ],
				'period'     => [ 'type' => 'string', 'required' => false ],
				'date_start' => [ 'type' => 'string', 'required' => false ],
				'date_end'   => [ 'type' => 'string', 'required' => false ],
			],
		] );

		// The months of one person that are locked, for the person who pays commission.
		register_rest_route( $ns, '/commission/locked', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'locked' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [ 'user_id' => [ 'type' => 'integer', 'required' => true ] ],
		] );

		// What the whole business sold, as an answer or as a CSV file (ZCC_Sales).
		register_rest_route( $ns, '/commission/sales', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'sales' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [
				'period'     => [ 'type' => 'string', 'required' => false ],
				'date_start' => [ 'type' => 'string', 'required' => false ],
				'date_end'   => [ 'type' => 'string', 'required' => false ],
				'format'     => [ 'type' => 'string', 'required' => false ],
			],
		] );

		// Paid sales of some days that nobody is named for, for the administrator who gives them to somebody.
		register_rest_route( $ns, '/commission/unassigned', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'unassigned' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
			'args'                => [
				'date_start' => [ 'type' => 'string', 'required' => true ],
				'date_end'   => [ 'type' => 'string', 'required' => true ],
			],
		] );

		// Errors and omissions (ZCC_Errors): the list, one problem, any invoice number, and the marks. It reads; the marks are all it writes.
		register_rest_route( $ns, '/commission/errors', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'errors' ],
				'permission_callback' => [ __CLASS__, 'can_see_pay' ],
				'args'                => [
					'fresh'  => [ 'type' => 'boolean', 'required' => false ],
					'key'    => [ 'type' => 'string', 'required' => false ],
					'number' => [ 'type' => 'string', 'required' => false ],
				],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'errors_mark' ],
				'permission_callback' => [ __CLASS__, 'can_see_pay' ],
				'args'                => [
					'state' => [ 'type' => 'string', 'required' => true ],
					'note'  => [ 'type' => 'string', 'required' => false ],
					'key'   => [ 'type' => 'string', 'required' => false ],
					'kind'  => [ 'type' => 'string', 'required' => false ],   // with uid: all of one kind and one person
					'uid'   => [ 'type' => 'string', 'required' => false ],
				],
			],
		] );

		register_rest_route( $ns, '/commission/rep-override', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'rep_override' ],
			'permission_callback' => [ __CLASS__, 'can_see_pay' ],
		] );

		// A sale with something in question: pay it as it was worked out, pay this person nothing on it, or take that back.
		register_rest_route( $ns, '/commission/settle', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'settle' ],
			'permission_callback' => [ __CLASS__, 'can_see_pay' ],
			'args'                => [
				'user_id'    => [ 'type' => 'integer', 'required' => true ],
				'invoice_id' => [ 'type' => 'integer', 'required' => true ],
				'say'        => [ 'type' => 'string', 'required' => true ],
				'asked'      => [ 'type' => 'string', 'required' => false ],
			],
		] );

		register_rest_route( $ns, '/commission/self-test', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'self_test' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
		] );

		// The payer locks a person's ended month after paying it (POST; the server works it out).
		register_rest_route( $ns, '/commission/lock-month', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'lock_month' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [
				'user_id' => [ 'type' => 'integer', 'required' => true ],
				'month'   => [ 'type' => 'string', 'required' => true ],
				'shown'   => [ 'type' => 'number', 'required' => false ],   // what the page said before the button was pressed
			],
		] );

		// Lines of a name are work or a fee, and cost the business nothing.
		register_rest_route( $ns, '/commission/no-cost', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'no_cost' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
			'args'                => [
				'name'      => [ 'type' => 'string', 'required' => true ],
				'take_back' => [ 'type' => 'boolean', 'required' => false ],
			],
		] );

		// One invoice drawn inside the app, read live; and the customer link to copy.
		register_rest_route( $ns, '/commission/invoice', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'invoice' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
			'args'                => [
				'number' => [ 'type' => 'string', 'required' => true ],
				'where'  => [ 'type' => 'string', 'required' => false ],
				'target' => [ 'type' => 'integer', 'required' => false ],
			],
		] );
		register_rest_route( $ns, '/commission/invoice-link', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'invoice_link' ],
			'permission_callback' => [ __CLASS__, 'can_access' ],
		] );

		// Review items and Ai proposals: administrators who may see costs.
		register_rest_route( $ns, '/commission/review', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'review' ],
			'permission_callback' => [ __CLASS__, 'can_see_pay' ],
		] );
		register_rest_route( $ns, '/commission/ai-propose', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'ai_propose' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
			'args'                => [ 'period' => [ 'type' => 'string', 'required' => false ] ],
		] );
		register_rest_route( $ns, '/commission/ai-settle', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'ai_settle' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
		] );
		register_rest_route( $ns, '/commission/material-report', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'material_report' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
			'args'                => [
				'user_id' => [ 'type' => 'integer', 'required' => true ],
				'month'   => [ 'type' => 'string', 'required' => true ],
				'rules'   => [ 'type' => 'string', 'required' => false ],
			],
		] );

		// Administrators only: how many invoices of a period name a salesperson (ZCC_Coverage).
		register_rest_route( $ns, '/commission/coverage', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'coverage' ],
			'permission_callback' => [ __CLASS__, 'can_admin' ],
			'args'                => [ 'period' => [ 'type' => 'string', 'required' => false ] ],
		] );
	}

	public static function can_access( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return new WP_Error( 'zcc_forbidden', 'Login required.', [ 'status' => 401 ] );
		}
		if ( class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) && 'kiosk' === ZDZ_Capabilities::tier_of( $uid ) ) {
			return new WP_Error( 'zcc_forbidden', 'Not available on the shared device.', [ 'status' => 403 ] );
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return ZDZ_Plugin_API::user_can_access_app( $uid, ZCC_APP_ID ) ? true : new WP_Error( 'zcc_forbidden', 'No access to this app.', [ 'status' => 403 ] );
		}
		return true;
	}

	public static function can_admin( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		return ( current_user_can( 'manage_options' ) && ZCC_Visibility::may_see_costs( $uid ) ) ? true : new WP_Error( 'zcc_forbidden', 'Admin only.', [ 'status' => 403 ] );
	}

	/** The same, and other people's commission: an administrator who was denied it sees nobody's. */
	public static function can_see_pay( WP_REST_Request $req ) {
		$may = self::can_admin( $req );
		return true !== $may || ZCC_Visibility::is_pay_admin( get_current_user_id() ) ? $may : new WP_Error( 'zcc_forbidden', __( 'You may not see other people\'s commission.', 'zorderz' ), [ 'status' => 403 ] );
	}

	/**
	 * The days a request asks for: { date_start, date_end, label }, from two dates or a period ZCC_Period reads; without either,
	 * this month. A WP_Error with a sentence when it cannot be read, so that nothing is answered for days nobody asked about.
	 */
	private static function window( WP_REST_Request $req ) {
		$ds = self::word( $req, 'date_start' );
		$de = self::word( $req, 'date_end' );
		if ( '' !== $ds || '' !== $de ) {
			// The window also names the months its draft rows are filed under, so a date that is not one is refused.
			if ( ! ZCC_Period::is_day( $ds ) || ! ZCC_Period::is_day( $de ) || $ds > $de ) {
				return new WP_Error( 'zcc_bad_dates', __( 'Dates must be YYYY-MM-DD, the first one no later than the second.', 'zorderz' ), [ 'status' => 400 ] );
			}
			return [ 'date_start' => $ds, 'date_end' => $de, 'label' => ZCC_Period::span( $ds, $de ) ];
		}
		$said = self::word( $req, 'period' );
		$got  = ZCC_Period::read( '' !== $said ? $said : 'this_month', current_time( 'Y-m-d' ) );
		return $got ? $got : new WP_Error( 'zcc_bad_period', ZCC_Period::refusal( $said ), [ 'status' => 400 ] );
	}

	private static function word( WP_REST_Request $req, string $key ): string {
		$v = $req->get_param( $key );
		return is_scalar( $v ) ? trim( (string) $v ) : ( null === $v ? '' : '?' );
	}

	/** One person's commission, invoice by invoice (ZCC_Statement), as the person asking may see it. */
	public static function calculate( WP_REST_Request $req ) {
		if ( ! class_exists( 'ZCC_ZANA_Bridge' ) ) {
			return new WP_Error( 'zcc_unavailable', 'Bridge unavailable.', [ 'status' => 503 ] );
		}
		$window = self::window( $req );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		$payload = [
			'subject'            => self::word( $req, 'subject' ),
			'period'             => self::word( $req, 'period' ),
			'status'             => self::word( $req, 'status' ),
			'statement'          => true,
			'requesting_user_id' => get_current_user_id(),
		];
		if ( '' !== self::word( $req, 'date_start' ) ) {
			$payload['date_start'] = $window['date_start'];
			$payload['date_end']   = $window['date_end'];
		}
		return rest_ensure_response( ZCC_ZANA_Bridge::commission_calc_for_zana( $payload ) );
	}

	/** Which months of one person are locked, by whom, and at what commission (ZCC_Ledger::months()). */
	public static function locked( WP_REST_Request $req ) {
		if ( ! ZCC_Visibility::is_pay_admin( get_current_user_id() ) ) {
			return new WP_Error( 'zcc_forbidden', __( 'Only the person who pays commission can see which months are locked.', 'zorderz' ), [ 'status' => 403 ] );
		}
		$out = [];
		foreach ( ZCC_Ledger::months( (int) $req->get_param( 'user_id' ) ) as $m ) {
			$out[] = [ 'name' => ZCC_Month_Lock::month_name( $m['month'] ) ] + $m;
		}
		return rest_ensure_response( [ 'months' => $out ] );
	}

	public static function units( WP_REST_Request $req ) {
		if ( ! class_exists( 'ZCC_ZANA_Bridge' ) ) {
			return new WP_Error( 'zcc_unavailable', 'Bridge unavailable.', [ 'status' => 503 ] );
		}
		return rest_ensure_response( ZCC_ZANA_Bridge::unit_counts_for_zana( [
			'period'             => self::word( $req, 'period' ),
			'requesting_user_id' => get_current_user_id(),
		] ) );
	}

	/** What the business sold in some days; with format=csv { name, csv }, the file for the page to save. */
	public static function sales( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		if ( ! ZCC_Visibility::may_see_sales( $uid ) ) {
			return new WP_Error( 'zcc_forbidden', __( 'Only somebody who may see everybody’s commission can see what the business sold.', 'zorderz' ), [ 'status' => 403 ] );
		}
		$window = self::window( $req );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		try {
			$report = ZCC_Sales::report( $window['date_start'], $window['date_end'] );
		} catch ( \Throwable $e ) {
			return self::unread();
		}
		if ( 'csv' === self::word( $req, 'format' ) ) {
			if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				ZDZ_Admin_Dashboard::log_action( $uid, 'sales_file', $window['date_start'] . ' ' . $window['date_end'] . ' (' . $report['total']['invoices'] . ')', ZCC_APP_ID );
			}
			return rest_ensure_response( [ 'name' => 'sales-' . $window['date_start'] . '-' . $window['date_end'] . '.csv', 'csv' => ZCC_Sales::csv( $report ) ] );
		}
		return rest_ensure_response( $report + [ 'date_start' => $window['date_start'], 'date_end' => $window['date_end'] ] );
	}

	/**
	 * The paid and partly paid invoices of some days that nobody is paid on: rows of { invoice_id, number, customer, date,
	 * amount, why, code, hint }. `code` is a person it may belong to and `hint` says why (they made the estimate, or their
	 * initials stand in it); it is chosen in advance on the page and never given by itself.
	 */
	public static function unassigned( WP_REST_Request $req ) {
		$window = self::window( $req );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		$list = ZCC_FreshBooks::get_invoices( $window['date_start'], $window['date_end'], ZCC_Sales::STATUSES );
		if ( ! $list && '' !== ZCC_FreshBooks::last_error() ) {
			return self::unread();
		}
		$rows = [];
		$ask  = [];
		ZCC_Attribution::ready( $list );
		foreach ( $list as $inv ) {
			$who = ZCC_Attribution::resolve( $inv, 'sale' );
			if ( in_array( $who['status'], [ 'one', 'shared' ], true ) || (int) $inv['invoice_id'] <= 0 ) {
				continue;
			}
			$key         = '#' . $inv['invoice_id'];
			$ask[ $key ] = ZCC_Attribution::review_row( $inv, $who );
			$rows[ $key ] = [
				'invoice_id' => (int) $inv['invoice_id'],
				'number'     => (string) $inv['invoice_number'],
				'customer'   => (string) $inv['customer_name'],
				'date'       => ZCC_FreshBooks::day_of( $inv, 'paid' ),
				'codes'      => $who['unresolved_codes'],
				'amount'     => round( (float) $inv['total_amount'], 2 ),
				'why'        => ZCC_Attribution::reason_text( $who['reason'] ) . ( $who['unresolved_codes'] ? ' (' . implode( ', ', $who['unresolved_codes'] ) . ')' : '' ),
				'code'       => (string) $inv['initials_only'],
				/* translators: %s: somebody's initials */
				'hint'       => '' !== (string) $inv['initials_only'] ? sprintf( __( 'Its words have the initials %s.', 'zorderz' ), $inv['initials_only'] ) : '',
			];
		}
		foreach ( ZCC_Admin::who_sold( $ask ) as $key => $w ) {
			/* translators: 1: a person, 2: the number of an estimate */
			$rows[ $key ] = [ 'code' => (string) $w['code'], 'hint' => sprintf( __( '%1$s made estimate %2$s for it.', 'zorderz' ), $w['name'], $w['estimate'] ) ] + $rows[ $key ];
		}
		usort( $rows, static function ( $a, $b ) { return strcmp( $b['date'], $a['date'] ); } );
		return rest_ensure_response( [ 'invoices' => $rows, 'read' => count( $list ) ] );
	}

	public static function errors( WP_REST_Request $req ) {
		return self::looked( static function () use ( $req ) {
			if ( '' !== self::word( $req, 'number' ) ) {
				return ZCC_Errors::lookup( self::word( $req, 'number' ) );
			}
			$key = (string) $req->get_param( 'key' );
			if ( '' === $key ) {
				return ZCC_Errors::for_page( ZCC_Errors::scan( (bool) $req->get_param( 'fresh' ) ) );
			}
			return ZCC_Errors::detail( $key ) ?? [ 'ok' => false, 'message' => __( 'That one is not on the list any more. Press "Check again".', 'zorderz' ) ];
		} );
	}

	public static function errors_mark( WP_REST_Request $req ) {
		return self::looked( static function () use ( $req ) {
			$key  = (string) $req->get_param( 'key' );
			$keys = '' !== $key ? [ $key ] : ZCC_Errors::open_keys( (string) $req->get_param( 'kind' ), (string) $req->get_param( 'uid' ) );
			return ZCC_Errors::mark( $keys, (string) $req->get_param( 'state' ), sanitize_text_field( (string) $req->get_param( 'note' ) ), get_current_user_id() )
				? ZCC_Errors::for_page( ZCC_Errors::scan() )
				: [ 'ok' => false, 'message' => __( 'That could not be saved. Press "Check again" and try once more.', 'zorderz' ) ];
		} );
	}

	/** An answer of ZCC_Errors; a record that could not be read is said, never "nothing found". */
	private static function looked( callable $what ) {
		try {
			$r = $what();
		} catch ( \Throwable $e ) {
			error_log( 'ZCC errors and omissions: ' . get_class( $e ) . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() );   // where, never what
			return new WP_Error( 'zcc_unreadable', __( 'The records could not be read just now, so nothing is shown. Try again in a minute.', 'zorderz' ), [ 'status' => 424 ] );   // not a 5xx: of one, the kit says its own sentence
		}
		return isset( $r['ok'] ) && ! $r['ok'] ? new WP_Error( 'zcc_errors', $r['message'], [ 'status' => 404 ] ) : rest_ensure_response( $r );
	}

	/** The billing system did not answer, or is not connected: said, never an answer of nothing. */
	private static function unread(): WP_Error {
		return ZCC_FreshBooks::is_connected()
			? new WP_Error( 'zcc_unreadable', __( 'The invoices could not be loaded just now. Try again in a minute.', 'zorderz' ), [ 'status' => 503 ] )
			: new WP_Error( 'zcc_not_connected', __( 'The billing system is not connected.', 'zorderz' ), [ 'status' => 503 ] );
	}

	/**
	 * A piece worker's own paycheck for some days: only the jobs attributed to them. A pay admin
	 * may ask for someone else's with `subject` (a user id). The rates are the worker's own, so
	 * both see them.
	 */
	public static function pay( WP_REST_Request $req ) {
		$uid     = get_current_user_id();
		$subject = (int) $req->get_param( 'subject' );
		if ( $subject > 0 && $subject !== $uid ) {
			if ( ! ZCC_Visibility::is_pay_admin( $uid ) ) {
				return new WP_Error( 'zcc_forbidden', 'Only the person who pays may see another person\'s pay.', [ 'status' => 403 ] );
			}
		} else {
			$subject = $uid;
		}
		$plan = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::get_plan( $subject ) : [ 'is_piece_worker' => false ];
		if ( empty( $plan['is_piece_worker'] ) ) {
			return new WP_Error( 'zcc_forbidden', 'Not a piece worker.', [ 'status' => 403 ] );
		}
		$window = self::window( $req );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		$out = ZCC_Installer_Pay::run_paycheck_for_party( $subject, $window['date_start'], $window['date_end'] ) + [
			'subject'     => (string) ( $plan['display_name'] ?? '' ),
			'subject_uid' => $subject,
			'period'      => $window['label'],
			'date_start'  => $window['date_start'],
			'date_end'    => $window['date_end'],
			'estimate'    => ! ZDZ_Compensation::piece_is_estimate() ? '' : ( $subject === $uid
				? __( 'An estimate: what your work would come to by the piece. You are not paid from it.', 'zorderz' )
				: __( 'An estimate: what the work would come to by the piece. Nobody is paid from it.', 'zorderz' ) ),
		];
		if ( ! empty( $out['fetch_failed'] ) ) {
			unset( $out['paycheck'] );   // nothing was read: a paycheck of 0 would look like one
			$out['message'] = __( 'The invoices could not be loaded just now. Try again in a minute.', 'zorderz' );
		}
		// The review rows name invoice numbers and people, and the other count is not what is paid: only the payer reads them.
		if ( ! ZCC_Visibility::is_pay_admin( $uid ) ) {
			$out['review_count'] = count( (array) ( $out['review'] ?? [] ) );
			unset( $out['review'] );
			return rest_ensure_response( $out );
		}
		$out['review'] = array_map( static function ( $r ) { return $r + [ 'why' => ZCC_Attribution::reason_text( (string) ( $r['reason'] ?? '' ) ) ]; }, (array) ( $out['review'] ?? [] ) );
		if ( empty( $out['fetch_failed'] ) ) {
			try {
				$check = ZCC_Pieces_Check::beside( $subject, ZCC_Installer_Pay::pay_invoices( $window['date_start'], $window['date_end'] )['counted'] );   // the read the pay was just made from, out of memory
			} catch ( \Throwable $e ) {
				error_log( 'ZCC pieces check: not made (' . get_class( $e ) . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a reason, never a name or a number
				$check = [ 'failed' => true ];   // the pay stands all the same
			}
			$out += $check ? [ 'check' => $check ] : [];
		}
		return rest_ensure_response( $out );
	}

	public static function lock_month( WP_REST_Request $req ) {
		$shown = $req->get_param( 'shown' );
		return rest_ensure_response( ZCC_Month_Lock::answer( get_current_user_id(), (int) $req->get_param( 'user_id' ), (string) $req->get_param( 'month' ), is_numeric( $shown ) ? (float) $shown : null ) );
	}

	public static function invoice( WP_REST_Request $req ) {
		$where = (string) ( $req->get_param( 'where' ) ?: 'commission' );
		return rest_ensure_response( ZCC_Invoice_View::answer( get_current_user_id(), (string) $req->get_param( 'number' ), $where, (int) $req->get_param( 'target' ) ) );
	}

	public static function invoice_link( WP_REST_Request $req ) {
		$where = (string) ( $req->get_param( 'where' ) ?: 'commission' );
		return rest_ensure_response( ZCC_Invoice_View::link_answer( get_current_user_id(), (string) $req->get_param( 'number' ), $where, (int) $req->get_param( 'target' ) ) );
	}

	public static function review( WP_REST_Request $req ) {
		$items = [];
		foreach ( ZCC_Review::open() as $key => $r ) {
			$items[] = [ 'key' => $key, 'why' => ZCC_Review::why( $r ) ] + $r;
		}
		return rest_ensure_response( [ 'items' => $items, 'proposals' => ZCC_Ai::all() ] );
	}

	public static function ai_propose( WP_REST_Request $req ) {
		$window = self::window( $req );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		$invoices = ZCC_FreshBooks::get_invoices( $window['date_start'], $window['date_end'] );
		if ( ! $invoices && '' !== ZCC_FreshBooks::last_error() ) {
			return new WP_Error( 'zcc_unreadable', __( 'The invoices could not be loaded just now. Try again in a minute.', 'zorderz' ), [ 'status' => 503 ] );   // never "no unclear lines"
		}
		return rest_ensure_response( ZCC_Ai::propose( ZCC_Ai::unclear_lines( $invoices ), get_current_user_id() ) );
	}

	public static function ai_settle( WP_REST_Request $req ) {
		$decision = 'confirm' === (string) $req->get_param( 'decision' ) ? 'confirm' : 'reject';
		return rest_ensure_response( ZCC_Ai::settle( (string) $req->get_param( 'key' ), $decision, sanitize_key( (string) $req->get_param( 'item_id' ) ), get_current_user_id() ) );
	}

	public static function material_report( WP_REST_Request $req ) {
		return rest_ensure_response( ZCC_Material_Cost::report_row( (int) $req->get_param( 'user_id' ), (string) $req->get_param( 'month' ), null, 'goods' === $req->get_param( 'rules' ) ? 'goods' : 'material' ) );
	}

	public static function rep_override( WP_REST_Request $req ) {
		$invoice_id = (int) $req->get_param( 'invoice_id' );
		if ( 'remove' === (string) $req->get_param( 'action' ) || $req->get_param( 'take_back' ) ) {
			return rest_ensure_response( ZCC_Held::take_gift_back( $invoice_id, get_current_user_id() ) );
		}
		$codes = $req->get_param( 'codes' );
		$item  = [ 'invoice_id' => $invoice_id, 'invoice_number' => (string) $req->get_param( 'note' ), 'month' => (string) $req->get_param( 'month' ), 'codes' => is_array( $codes ) ? array_filter( $codes, 'is_string' ) : [] ];
		return rest_ensure_response( ZCC_Held::give( ( ZCC_Review::open()[ ZCC_Review::key( [ 'role' => 'sale', 'invoice_id' => $invoice_id ] ) ] ?? [] ) + $item, (string) $req->get_param( 'rep_code' ), get_current_user_id() ) );
	}

	/** An administrator settles a sale in question. The decision belongs to the questions they read (`asked`, ZCC_Held). */
	public static function settle( WP_REST_Request $req ) {
		$party   = (int) $req->get_param( 'user_id' );
		$invoice = (int) $req->get_param( 'invoice_id' );
		$say     = self::word( $req, 'say' );
		$done    = 'back' === $say ? ZCC_Held::take_back( ZCC_Held::key( $party, $invoice ), get_current_user_id() )
			: ZCC_Held::settle( 'held:' . $invoice . ':' . $party, $say, self::word( $req, 'asked' ), get_current_user_id() );
		return $done['ok'] ? rest_ensure_response( $done ) : new WP_Error( 'zcc_not_settled', $done['message'], [ 'status' => 409 ] );
	}

	/** An administrator says that lines of a name cost nothing (ZCC_Reading, `no_cost_lines`). */
	public static function no_cost( WP_REST_Request $req ) {
		$name = ZCC_Reading::line_name( [ 'desc_head' => self::word( $req, 'name' ) ] );
		if ( ! empty( $req->get_param( 'take_back' ) ) ) {
			ZCC_Reading::add_no_cost( $name, true );
			return rest_ensure_response( [ 'ok' => true, 'message' => __( 'Taken back.', 'zorderz' ) ] );
		}
		return ZCC_Reading::add_no_cost( $name )
			/* translators: %s: the name of an invoice line */
			? rest_ensure_response( [ 'ok' => true, 'message' => sprintf( __( 'Lines called "%s" are work or a fee from now on, without a cost. The list is under Settings, Commission, Reading invoices.', 'zorderz' ), $name ) ] )
			: new WP_Error( 'zcc_not_kept', __( 'That did not work. Write the name under Settings, Commission, Reading invoices.', 'zorderz' ), [ 'status' => 400 ] );
	}

	public static function self_test( WP_REST_Request $req ) {
		return rest_ensure_response( class_exists( 'ZCC_Self_Test' ) ? ZCC_Self_Test::run() : [ 'passed' => false, 'error' => 'self-test unavailable' ] );
	}

	/**
	 * The coverage of a period (this month by default): ZCC_Coverage::snapshot(). It names no person.
	 */
	public static function coverage( WP_REST_Request $req ) {
		if ( ! class_exists( 'ZCC_Coverage' ) || ! class_exists( 'ZCC_FreshBooks' ) ) {
			return new WP_Error( 'zcc_unavailable', 'Coverage unavailable.', [ 'status' => 503 ] );
		}
		$window = self::window( $req );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		if ( ! ZCC_FreshBooks::is_connected() ) {
			return new WP_Error( 'zcc_not_connected', __( 'The billing system is not connected, so there is nothing to measure.', 'zorderz' ), [ 'status' => 503 ] );
		}
		$invoices = ZCC_FreshBooks::get_invoices( $window['date_start'], $window['date_end'] );
		if ( ! $invoices && '' !== ZCC_FreshBooks::last_error() ) {
			return new WP_Error( 'zcc_unreadable', __( 'The invoices could not be loaded just now. Try again in a minute.', 'zorderz' ), [ 'status' => 503 ] );
		}
		return rest_ensure_response( ZCC_Coverage::snapshot( $invoices ) );
	}
}
