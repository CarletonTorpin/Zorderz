<?php
/**
 * ZJOB_Installer_Suggest — who does the work of a sold job: Territories suggests, a person confirms.
 *
 * Territories answers from its own rules (the read verb territories.installer_for). This class asks it for an opened
 * Project and hands the answer to the People block (ZJOB_Project_People), which shows it with Yes and Another.
 *
 * WHEN IT ASKS. Only for a sold job whose work is not finished, not called off, and has nobody confirmed for it yet. ONE
 * ASKER A JOB, so there is one decision a job (Territories keeps a decision by who asks): its salesperson (the confirmed
 * one, else the one person its estimate names), or, only when there is none, an administrator. Always as the signed-in
 * person: the registry stamps who asks, and Territories checks them again.
 *
 * ONE ANSWER A JOB, KEPT. An answer that names somebody is kept for the Project (option OPT, the newest KEEP_MAX). The
 * salesperson and administrators are shown it afterwards without asking again, and whoever confirms, whoever that is,
 * reports that same decision once a part. An answer that names nobody (a rule still being tried out) is not kept, and
 * nothing on the screen changes.
 *
 * TWO PARTS. A rule may give one person part of the work and somebody else the rest: part 0 is the `installer` step, part 1
 * the `installer2` step, which is on the Project only then (or once somebody is confirmed for it).
 *
 * WHAT IT SENDS. The postal code, the work lines in words (no amount, never the line with the address), the salesperson's
 * user id and the key "project-<id>", so the same job asked again is the same decision. Never the customer. A test Project
 * of a Privacy View account is never asked about, and Territories never hears of it.
 *
 * WHAT IT TELLS. When somebody is confirmed while a decision stands:
 *     do_action( 'zjob_installer_confirmed', $decision_id, $user_id, $job_number, $part )
 * whether it was the person suggested or another. $job_number is the Project's code when it is a short number, else ''.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Installer_Suggest {

	/** project id => { decision_id, user_id, why, others[], parts[]?, at, reported[2] } */
	const OPT      = 'zjob_installer_answers';
	const KEEP_MAX = 500;

	/** @var array<string,?array> "project|asker" => the answer, once a request */
	private static $memo = array();

	public static function flush_memo(): void {
		self::$memo = array();
	}

	/* ── which jobs, which people ───────────────────────────────────────────────────────────────────────── */

	/** Sold, and still to be done: accepted, invoiced or with a job on it; not finished, not called off. */
	public static function won( array $project, array $jobs ): bool {
		$pid   = (string) ( $project['id'] ?? '' );
		$state = (string) ( $project['state'] ?? '' );
		if ( '' === $pid || 'cancelled' === $state || ZJOB_My_Next::is_installed( $state, $jobs ) ) {
			return false;
		}
		if ( ! ZJOB_My_Next::is_sold( $jobs ) && ! in_array( Zjob_Project::quote_state( $pid ), array( 'accepted', 'invoiced' ), true ) ) {
			return false;
		}
		$gate = class_exists( 'ZJOB_Order_Gate' ) ? ZJOB_Order_Gate::view( $project, $jobs ) : null;
		return empty( $gate['cancelled'] );
	}

	/** The one person who asks for this job: its salesperson, else (it has none) an administrator. */
	private static function is_asker( int $viewer, array $project, array $jobs ): bool {
		$seller = ZJOB_Project_People::seller_of( $project, $jobs );
		return $seller > 0 ? $seller === $viewer : ZJOB_Project_People::is_admin( $viewer );
	}

	/** Is the suggestion for this person to answer: the job's salesperson, or an administrator? */
	private static function is_for( int $viewer, array $project, array $jobs ): bool {
		return $viewer > 0 && ( ZJOB_Project_People::seller_of( $project, $jobs ) === $viewer || ZJOB_Project_People::is_admin( $viewer ) );
	}

	/* ── the kept answer ────────────────────────────────────────────────────────────────────────────────── */

	public static function kept( string $pid ): ?array {
		$all = get_option( self::OPT, array() );
		$a   = is_array( $all ) ? ( $all[ $pid ] ?? null ) : null;
		return is_array( $a ) && ! empty( $a['decision_id'] ) && ! empty( $a['user_id'] ) ? $a : null;
	}

	private static function keep( string $pid, array $a ): void {
		$all         = get_option( self::OPT, array() );
		$all         = is_array( $all ) ? $all : array();
		$all[ $pid ] = $a;
		if ( count( $all ) > self::KEEP_MAX ) {
			uasort( $all, static function ( $x, $y ) { return strcmp( (string) ( $y['at'] ?? '' ), (string) ( $x['at'] ?? '' ) ); } );
			$all = array_slice( $all, 0, self::KEEP_MAX, true );
		}
		update_option( self::OPT, $all, false );
	}

	/* ── asking ─────────────────────────────────────────────────────────────────────────────────────────── */

	/** The postal code the Project's address ends with, read as the business's country writes them; '' for none. */
	public static function zip( string $address ): string {
		if ( class_exists( 'ZDZ_Postcode' ) && method_exists( 'ZDZ_Postcode', 'at_end' ) ) {
			$k = (string) ( ZDZ_Postcode::at_end( $address )[0] ?? '' );
			if ( '' !== $k || ! ZDZ_Postcode::zip() ) {
				return $k;
			}
		}
		return preg_match_all( '/(?<!\d)(\d{5})(?:-\d{4})?(?!\d)/', $address, $m ) ? (string) end( $m[1] ) : '';
	}

	/** The work lines as they are sent: names and descriptions with no amount. */
	private static function lines( array $project ): array {
		$out = array();
		foreach ( class_exists( 'ZJOB_Part_Sold' ) ? ZJOB_Part_Sold::shown( (string) $project['id'] ) : array() as $row ) {
			foreach ( ZJOB_Part_Sold::lines_of( $row, false ) as $l ) {
				$out[] = array( 'name' => $l['name'], 'desc' => $l['detail'] );
			}
		}
		return $out;
	}

	/**
	 * Territories' answer for this sold job: the kept one, else asked now when this is the person who asks for it, or null
	 * (not sold, not for them, no Territories, nobody named). Never throws. $show: it is wanted for the screen, so only for
	 * whom it is meant; false: somebody is confirming, and whoever may confirm reports the kept decision.
	 */
	public static function ask( array $project, array $jobs, int $viewer, bool $show = true ): ?array {
		$pid = (string) ( $project['id'] ?? '' );
		if ( '' === $pid || $viewer <= 0 || get_current_user_id() !== $viewer || ! self::won( $project, $jobs ) || ( $show && ! self::is_for( $viewer, $project, $jobs ) )
			|| ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $pid ) ) ) {
			return null;
		}
		$kept = self::kept( $pid );
		if ( $kept ) {
			return $kept;
		}
		$k = $pid . '|' . $viewer;
		if ( ! array_key_exists( $k, self::$memo ) ) {
			self::$memo[ $k ] = null;
			if ( self::is_asker( $viewer, $project, $jobs ) ) {
				$out = self::shape( (array) ZJOB_Project_People::ask_installer( $pid, self::lines( $project ), self::zip( (string) ( $project['customer_address'] ?? '' ) ), ZJOB_Project_People::seller_of( $project, $jobs ) ) );
				if ( $out ) {
					$out += array( 'at' => gmdate( 'Y-m-d H:i:s' ), 'reported' => array( false, false ) );
					self::keep( $pid, $out );
				}
				self::$memo[ $k ] = $out;
			}
		}
		return self::$memo[ $k ];
	}

	private static function text( $s, int $max ): string {
		return mb_substr( sanitize_text_field( is_scalar( $s ) ? (string) $s : '' ), 0, $max );
	}

	/** Real people of a list of { user_id }, each once, without $but. @return int[] */
	private static function people( $list, int $but ): array {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $o ) {
			$u = (int) ( is_array( $o ) ? ( $o['user_id'] ?? 0 ) : 0 );
			if ( $u > 0 && $u !== $but && ! in_array( $u, $out, true ) && get_userdata( $u ) ) {
				$out[] = $u;
			}
		}
		return $out;
	}

	/** Territories' answer as the People block uses it, or null when it names nobody. */
	public static function shape( array $a ): ?array {
		$uid = (int) ( $a['user_id'] ?? 0 );
		$did = (int) ( $a['decision_id'] ?? 0 );
		if ( empty( $a['success'] ) || ! empty( $a['denied'] ) || 'live' !== ( $a['mode'] ?? '' ) || $uid <= 0 || $did <= 0 || ! get_userdata( $uid ) ) {
			return null;
		}
		$out   = array( 'user_id' => $uid, 'why' => self::text( $a['why'] ?? '', 240 ), 'others' => self::people( $a['others'] ?? array(), $uid ), 'decision_id' => $did );
		$parts = array_values( is_array( $a['people'] ?? null ) ? $a['people'] : array() );
		if ( 2 === count( $parts ) && $uid === (int) ( $parts[0]['user_id'] ?? 0 ) ) {
			foreach ( $parts as $p ) {
				$pu             = (int) ( $p['user_id'] ?? 0 );
				$pu             = $pu > 0 && get_userdata( $pu ) ? $pu : 0; // nobody found for the rest: the usual people are listed there
				$out['parts'][] = array(
					'user_id' => $pu,
					'why'     => self::text( $p['why'] ?? '', 240 ),
					'others'  => self::people( $p['others'] ?? array(), $pu ),
					'labels'  => array_values( array_filter( array_map( static function ( $l ) { return self::text( $l, 60 ); }, array_slice( (array) ( $p['labels'] ?? array() ), 0, 12 ) ), 'strlen' ) ),
				);
			}
			$out['others'] = $out['parts'][0]['others'];
			$out['why']    = '' !== $out['parts'][0]['why'] ? $out['parts'][0]['why'] : $out['why'];
		}
		return $out;
	}

	/** An answer's part for a step: { user_id, why, others, labels }. Null for any other step, or when there is no such part. */
	public static function part_for( ?array $answer, string $role ): ?array {
		if ( ! $answer || ! in_array( $role, array( 'installer', 'installer2' ), true ) ) {
			return null;
		}
		if ( 'installer2' === $role ) {
			return $answer['parts'][1] ?? null;
		}
		return $answer['parts'][0] ?? array( 'user_id' => (int) $answer['user_id'], 'why' => (string) $answer['why'], 'others' => (array) $answer['others'], 'labels' => array() );
	}

	/** Does the kept answer give the work to two people? */
	public static function two_parts( string $pid ): bool {
		return isset( self::kept( $pid )['parts'][1] );
	}

	/* ── telling ────────────────────────────────────────────────────────────────────────────────────────── */

	/** Somebody was confirmed for a step while $answer stands: Territories hears of it, once a part. True when it was told. */
	public static function confirmed( string $pid, string $role, int $user_id, ?array $answer, string $job_number ): bool {
		$part = 'installer2' === $role ? 1 : 0;
		$its  = self::part_for( $answer, $role );
		if ( $user_id <= 0 || ! $its || (int) $its['user_id'] <= 0 || ! empty( $answer['reported'][ $part ] ) || ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $pid ) ) ) {
			return false;
		}
		$kept = self::kept( $pid );
		if ( $kept && (int) $kept['decision_id'] === (int) $answer['decision_id'] ) {
			$kept['reported']          = array_pad( array_values( (array) ( $kept['reported'] ?? array() ) ), 2, false );
			$kept['reported'][ $part ] = true;
			self::keep( $pid, $kept );
		}
		try {
			do_action( 'zjob_installer_confirmed', (int) $answer['decision_id'], $user_id, $job_number, $part );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: an installer-confirmed listener failed - ' . $e->getMessage() );
		}
		return true;
	}
}
