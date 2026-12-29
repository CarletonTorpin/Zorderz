<?php
/**
 * ZJOB_Billing_Gaps — which finished jobs have no invoice, or one that was deleted since: the read verb `jobs.billing_gaps`,
 * for the chat.
 *
 * Jobs that are done, as far as the person's own list of jobs reaches (ZJOB_Scope), newest first, one line per estimate: its
 * jobs are one bill. Whether work was invoiced is money: a line is given only where Zjob_Project_Visibility lets this person
 * see the Project's money, and the rest are counted and nothing more is said of them. A test of a Privacy View account and
 * the test jobs an administrator cleared are not read at all. Never the shared device, nor an account in Privacy View.
 *
 * Each line says one of (ZJOB_Part_Billing::of_estimates()):
 *   invoiced      there is an invoice
 *   marked        the billing system says the estimate is invoiced, and not which invoice it is
 *   gone          its invoice was deleted, and there is no other
 *   none          it is known that there is none
 *   unknown       it cannot be told now: the copy of the billing system is not whole, or not up to date
 *   no_estimate   the job hangs on no estimate, so nobody can tell from here
 * `none` is never said for want of knowing. No amount is part of the answer.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Billing_Gaps {

	const VERB = 'jobs.billing_gaps';
	/** Done jobs one answer reads, the newest. */
	const SCAN = 2000;

	public static function init(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
	}

	public static function register( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'verb'          => self::VERB,
			'provider'      => 'zjob',
			'app'           => defined( 'ZJOB_APP_ID' ) ? ZJOB_APP_ID : 'jobs',
			'tier'          => 'staff',
			'needs_app'     => false,     // the person's scope decides what is read, not the tile
			'callback'      => array( __CLASS__, 'from_capability' ),
			'kiosk'         => false,
			'kiosk_bounded' => false,
			'side_effect'   => false,
			'summary'       => 'Finished jobs with no invoice, or whose invoice was deleted, as far as the person may see. No amounts.',
		);
		return $caps;
	}

	/** The registry's call. */
	public static function from_capability( $args ): array {
		$args = is_array( $args ) ? $args : array();
		$uid  = (int) ( $args['user_id'] ?? 0 );
		$no   = static function ( string $words ): array {
			return array( 'success' => false, 'denied' => true, 'message' => $words, 'verb' => self::VERB );
		};
		if ( $uid <= 0 || ! empty( $args['is_kiosk'] ) || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) ) {
			return $no( __( 'That is not available on the shared device.', 'zorderz' ) );
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return $no( __( 'That is not available on your account.', 'zorderz' ) );
		}
		$got = self::read( $uid );
		if ( null === $got ) {
			return array( 'success' => false, 'message' => __( 'The list of jobs could not be read just now.', 'zorderz' ), 'verb' => self::VERB );
		}
		$out = array( 'success' => true, 'verb' => self::VERB ) + $got;
		return class_exists( 'ZJOB_Sealed' ) ? (array) ZJOB_Sealed::deep( $out ) : $out;
	}

	/** The person's done jobs, newest first; null when they could not be read. */
	private static function done( int $uid ): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! class_exists( 'ZJOB_DB' ) || ! class_exists( 'ZJOB_Scope' ) ) {
			return null;
		}
		$where = array( "status = 'done'" );
		$args  = array();
		$pred  = ZJOB_Scope::scope_predicate( ZJOB_Scope::for_user( $uid ) );
		if ( null !== $pred ) {
			$where[] = $pred[0];
			$args    = $pred[1];
		}
		$cleared = array_filter( array_map( 'intval', (array) ZJOB_Jobs::cleared_ids() ) );
		if ( $cleared ) {
			$where[] = 'id NOT IN (' . implode( ',', $cleared ) . ')';
		}
		$tests  = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::jobs_sql( $uid ) : '';
		$args[] = self::SCAN + 1;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table, the scope's fixed clauses with placeholders, whole numbers, and the test rule's own text.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, component, customer_name, customer_business, estimate_id, created_by, assigned_user_id, closed_at, worker_done_at, updated_at FROM ' . ZJOB_DB::table() . ' WHERE ' . implode( ' AND ', $where ) . $tests . ' ORDER BY COALESCE( closed_at, worker_done_at, updated_at ) DESC, id DESC LIMIT %d', $args ), ARRAY_A );
		return is_array( $rows ) && '' === (string) ( $wpdb->last_error ?? '' ) ? $rows : null;
	}

	/**
	 * { scanned, truncated, hidden: lines this person is not shown, as_of: how old the copy of the billing system is (UTC),
	 * groups: [ { customer, code, kinds, done (UTC), open_parts, estimate, invoice, state, est_gone } ] }, or null.
	 */
	public static function read( int $uid ): ?array {
		$jobs = self::done( $uid );
		if ( null === $jobs ) {
			return null;
		}
		$cut    = count( $jobs ) > self::SCAN;
		$jobs   = array_slice( $jobs, 0, self::SCAN );
		$of     = Zjob_Project::of_jobs( array_map( 'intval', array_column( $jobs, 'id' ) ) );
		$pids   = null === $of ? array() : array_values( array_unique( array_filter( $of, 'strlen' ) ) );
		$briefs = array();
		$on     = array();
		foreach ( array_chunk( $pids, 300 ) as $part ) {
			$b = Zjob_Project::brief( $part );
			$e = class_exists( 'ZJOB_Project_Follow' ) ? ZJOB_Project_Follow::estimates_of( $part ) : array();
			if ( null === $b || null === $e ) {
				return null;
			}
			$briefs += $b;
			$on     += $e;
		}
		if ( null === $of ) {
			return null;
		}
		$groups = self::group( $jobs, $of, $briefs, $on );

		// Who may see the money, asked before anything of the billing is read.
		$hidden = 0;
		foreach ( $groups as $k => $g ) {
			if ( ! Zjob_Project_Visibility::decide_money( $uid, $g['project'] ) ) {
				$hidden++;
				unset( $groups[ $k ] );
			}
		}
		$est = ZJOB_Part_Billing::of_estimates( array_filter( array_column( $groups, 'estimate_id' ) ) );
		if ( null === $est ) {
			return null;
		}
		$alone = array();
		foreach ( $groups as $g ) {
			if ( ! isset( $est[ $g['estimate_id'] ] ) && '' !== (string) $g['project']['id'] ) {
				$alone[] = (string) $g['project']['id'];
			}
		}
		$own = ZJOB_Part_Billing::read( $alone );
		$out = array();
		foreach ( $groups as $g ) {
			$out[] = self::line( $g, $est[ $g['estimate_id'] ] ?? null, $own[ (string) $g['project']['id'] ] ?? null );
		}
		return array( 'scanned' => count( $jobs ), 'truncated' => $cut, 'hidden' => $hidden, 'as_of' => ZJOB_Billing_Copy::as_of(), 'groups' => $out );
	}

	/**
	 * One line per estimate, else per Project, else per job, in the order the jobs came. PURE.
	 *
	 * @param array $of     job id => Project id or ''
	 * @param array $briefs Project id => Zjob_Project::brief()'s facts
	 * @param array $on     Project id => its estimates' ids, the first recorded first
	 */
	public static function group( array $jobs, array $of, array $briefs, array $on ): array {
		$out = array();
		foreach ( $jobs as $j ) {
			$pid = (string) ( $of[ (int) $j['id'] ] ?? '' );
			$eid = (int) $j['estimate_id'] > 0 ? (int) $j['estimate_id'] : (int) ( $on[ $pid ][0] ?? 0 );
			$key = $eid > 0 ? 'e' . $eid : ( '' !== $pid ? 'p' . $pid : 'j' . (int) $j['id'] );
			$at  = max( array_map( array( 'ZJOB_Installed_Counts', 'when' ), array( $j['closed_at'] ?? '', $j['worker_done_at'] ?? '' ) ) );
			$at  = '' !== $at ? $at : ZJOB_Installed_Counts::when( $j['updated_at'] ?? '' );
			if ( ! isset( $out[ $key ] ) ) {
				$p           = $briefs[ $pid ] ?? null;
				$name        = trim( (string) $j['customer_name'] );
				$out[ $key ] = array(
					'customer'    => '' !== $name ? $name : trim( (string) $j['customer_business'] ),
					'project'     => $p ? $p : array( 'id' => '', 'created_by' => 0, 'sp_code' => '', 'participants' => array(), 'confirmed' => array(), 'jobs' => array() ),
					'kinds'       => array(),
					'done'        => '',
					'estimate_id' => $eid,
				);
			}
			if ( '' === $pid ) { // a job on no Project is whose it is: its maker's and its worker's
				$out[ $key ]['project']['participants'] = array_values( array_unique( array_merge( $out[ $key ]['project']['participants'], array_filter( array( (int) $j['created_by'], (int) $j['assigned_user_id'] ) ) ) ) );
			}
			$kind = (string) $j['component'];
			if ( '' !== $kind && ! in_array( $kind, $out[ $key ]['kinds'], true ) ) {
				$out[ $key ]['kinds'][] = $kind;
			}
			$out[ $key ]['done'] = max( $out[ $key ]['done'], $at );
		}
		return $out;
	}

	/** A line as the chat gets it. PURE apart from the kinds' own words. */
	private static function line( array $g, ?array $e, ?array $p ): array {
		$live  = static function ( array $rows ): array {
			return array_filter( $rows, static function ( $r ) {
				return ! $r['draft'];
			} );
		};
		$from  = $e ? $e : $p;
		$state = 'no_estimate';
		$inv   = '';
		if ( $from && $live( $from['live'] ) ) {
			$state = 'invoiced';
		} elseif ( $from && $from['marked'] ) {
			$state = 'marked';
		} elseif ( $from && $from['gone'] ) {
			$state = 'gone';
			$inv   = (string) end( $from['gone'] )['number'];
		} elseif ( $e ) {
			$state = $e['none'] ? 'none' : 'unknown';
		}
		return array(
			'customer'   => $g['customer'],
			'code'       => (string) ( $g['project']['human_code'] ?? '' ),
			'kinds'      => array_map( static function ( $k ) {
				return function_exists( 'zjob_component_label' ) ? (string) zjob_component_label( $k ) : $k;
			}, $g['kinds'] ),
			'done'       => $g['done'],
			'open_parts' => count( array_filter( (array) ( $g['project']['jobs'] ?? array() ), static function ( $j ) {
				return ! in_array( (string) $j['status'], array( 'done', 'cancelled' ), true );
			} ) ),
			'estimate'   => $e ? $e['number'] : '',
			'invoice'    => $inv,
			'state'      => $state,
			'est_gone'   => $e && $e['est_gone'],
		);
	}
}
