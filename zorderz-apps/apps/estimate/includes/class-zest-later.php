<?php
/**
 * ZEST_Later - what a person did in Estimates while the billing system did not answer, and that has no document to carry it:
 * told when it answers again.
 *
 *   accepted   "Mark accepted" on an estimate it did not hear of, or does not have yet, or that a change still waits for
 *   customers  the corrected details of a customer (ZEST_Away_Client)
 *
 * It runs with the job that looks after the estimates (ZEST_Away::TEND), and soon after an estimate got its number. Never over
 * somebody's later word: an estimate is marked accepted only while it is open there and comes to what was accepted, or to what
 * this app has it at; else an administrator is told. Nothing here sends anything to a customer or makes a document.
 *
 * Option zest_later: [ row id => { at, n: tries, tot: what it came to } ]; the customers' is their own.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Later {

	const OPT = 'zest_later';
	/** Answers that did not take it before it is given up, and days. */
	const TRIES = 12;
	const DAYS  = 30;
	/** Things in one pass, and seconds for it. */
	const RUN   = 5;
	const RUN_S = 25;

	public static function init(): void {
		add_action( ZEST_Away::TEND, array( __CLASS__, 'run' ), 20, 0 );
	}

	/* ------------------------------------------------------------------ what waits */

	private static function all(): array {
		ZEST_Desk_Catchup::fresh_option( self::OPT );
		$a = get_option( self::OPT, array() );
		return is_array( $a ) ? array_filter( $a, 'is_array' ) : array();
	}

	/** Is there anything to tell? */
	public static function any(): bool {
		return array() !== self::all() || ZEST_Away_Client::any();
	}

	/** $k is $v now, at the end of the line (null: done with). $was: only while it still is that: a person may have pressed since. */
	private static function put( int $k, ?array $v, ?array $was = null ): void {
		ZEST_Desk_Catchup::locked( 'zest_later_w_lock', static function () use ( $k, $v, $was ) {
			$a = self::all();
			if ( null !== $was && $was != ( $a[ $k ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- in any order
				return;
			}
			unset( $a[ $k ] );
			if ( null !== $v ) {
				$a[ $k ] = $v;
			}
			$a ? update_option( self::OPT, $a, false ) : delete_option( self::OPT );
		} );
	}

	/** What an estimate comes to, as its paper adds it up. */
	private static function total( array $doc ): float {
		return round( ZEST_Line_Edits::total( ZEST_Line_Edits::lines_from_doc( $doc ) ), 2 );
	}

	private static function row_total( array $row ): float {
		return self::total( ZEST_Deposit_Check::doc_for( $row, false )[0] );
	}

	/* ------------------------------------------------------------------ noted */

	/**
	 * Is it known that the billing system cannot hear now that this estimate is accepted: a change of it waits here (an accepted
	 * one is not written into, so that goes first), it is not there yet, or it does not answer?
	 */
	public static function must_wait( array $row, int $uid ): bool {
		if ( ! class_exists( 'ZEST_Away' ) || ! ZEST_Away::connected() || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) ) {
			return false;
		}
		$rec = ZEST_Away::of( (int) $row['id'] );
		if ( null !== $rec && 'own' !== (string) $rec['kind'] && in_array( (string) $rec['state'], array( 'waits', 'saving' ), true ) ) {
			return true;
		}
		return '' !== (string) ( $row['billing_doc_id'] ?? '' ) && ZEST_Away::is_silent( $uid ) && ZEST_Away::active( $uid, (string) ( $row['customer_name'] ?? '' ), (string) ( $row['customer_org'] ?? '' ) );
	}

	/** This estimate was marked accepted, and the billing system did not hear it. false: that is not kept (the switch is off). */
	public static function accepted( array $row, int $uid ): bool {
		if ( ! class_exists( 'ZEST_Away' ) || ! ZEST_Away::connected()
			|| ( ! self::must_wait( $row, $uid ) && ! ZEST_Away::active( $uid, (string) ( $row['customer_name'] ?? '' ), (string) ( $row['customer_org'] ?? '' ) ) ) ) {
			return false;
		}
		self::put( (int) $row['id'], array( 'at' => time(), 'n' => 0, 'tot' => self::row_total( $row ) ) );
		ZEST_Away::soon();
		return true;
	}

	/* ------------------------------------------------------------------ told */

	/** One pass, one at a time. */
	public static function run(): void {
		if ( ! class_exists( 'ZEST_Away' ) || ! self::any() ) {
			return;
		}
		ZEST_Desk_Catchup::locked( 'zest_later_run_lock', static function () {
			if ( ZEST_Away::answers() ) {
				self::pass( microtime( true ) + self::RUN_S );
			}
		}, 120, 0.0, true );
	}

	private static function pass( float $until ): void {
		$n = 0;
		foreach ( self::all() as $id => $v ) {
			$id = (int) $id;
			if ( (int) ( $v['at'] ?? 0 ) < time() - self::DAYS * 86400 || (int) ( $v['n'] ?? 0 ) >= self::TRIES ) {
				self::put( $id, null );
				self::gave_up( $id );
				continue;
			}
			if ( $n >= self::RUN || microtime( true ) >= $until ) {
				return;
			}
			$row = ZEST_Access::row( $id );
			$rec = null !== $row ? ZEST_Away::of( $id ) : null;
			if ( null === $row || 'void' === (string) $row['status'] ) {
				self::put( $id, null, $v );
				continue;
			}
			if ( null !== $rec && in_array( (string) $rec['state'], array( 'waits', 'saving' ), true ) ) {
				continue;   // it is on its way, or a change of it: that goes first, and this was no try
			}
			if ( '' === (string) $row['billing_doc_id'] ) {
				self::put( $id, null, $v );   // it is this app's for good
				continue;
			}
			$n++;
			$did = self::tell_accepted( $row, $v );
			if ( 'quiet' === $did ) {
				self::put( $id, $v, $v );   // it does not answer yet: the next pass begins with another
				return;
			}
			self::put( $id, 'again' === $did ? array( 'n' => (int) $v['n'] + 1 ) + $v : null, $v );
		}
		ZEST_Away_Client::flush();
		ZEST_Away_Client::run( $until );
	}

	/** done (it is so there, or it is no longer ours to say) | again (it did not take it) | quiet (no answer). */
	private static function tell_accepted( array $row, array $v ): string {
		if ( empty( $row['accepted_at'] ) ) {
			return 'done';   // taken back since
		}
		$r = ZEST_Accept_Record::tell( (string) $row['billing_doc_id'], static function ( array $there ) use ( $row, $v ): bool {
			$raw = (array) ( $there['raw'] ?? array() );
			if ( 'declined' === strtolower( trim( is_scalar( $raw['display_status'] ?? '' ) ? (string) ( $raw['display_status'] ?? '' ) : '' ) ) ) {
				self::look( $row, __( 'It is declined there.', 'zorderz' ) );
				return false;
			}
			$is = self::total( $raw );
			if ( abs( $is - self::row_total( $row ) ) >= 0.05 && abs( $is - (float) ( $v['tot'] ?? 0 ) ) >= 0.05 ) {
				self::look( $row, __( 'Its total was changed there since.', 'zorderz' ) );
				return false;
			}
			return true;
		} );
		return array( 'silent' => 'quiet', 'not_told' => 'again', '' => 'quiet' )[ $r ] ?? 'done';
	}

	/** An administrator decides which word stands. */
	private static function look( array $row, string $why ): void {
		$num = (string) $row['billing_doc_num'];
		/* translators: 1: an estimate's number, 2: a sentence that says why */
		ZEST_Away::tell( 'accept_left', $num, (string) $row['billing_doc_id'], __( 'An accepted estimate to look at', 'zorderz' ), sprintf( __( 'Estimate #%1$s was marked accepted in Estimates, and is not accepted in the billing system. %2$s Look at it there and decide which stands.', 'zorderz' ), $num, $why ) );
	}

	private static function gave_up( int $id ): void {
		error_log( 'Zorderz Estimates: given up, the billing system was not told that estimate row ' . $id . ' is accepted.' );
		$row = ZEST_Access::row( $id );
		if ( null !== $row && ! empty( $row['accepted_at'] ) ) {
			self::look( $row, __( 'It was tried many times.', 'zorderz' ) );
		}
	}
}
