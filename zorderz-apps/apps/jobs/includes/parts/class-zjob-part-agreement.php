<?php
/**
 * ZJOB_Part_Agreement — what the customer's agreement says about where a Project stands, kept on the Project
 * (ZJOB_Project_Marks) so that the list can place it without asking anybody.
 *
 *   signed      online or on paper. A signature on paper never reaches a billing system, so without this the Project would go on
 *               as an open quote. It counts as accepted; ordering still waits for the go sign (ZJOB_Order_Gate).
 *   cancelled   the customer cancelled. The Project says so and stays in Sold and in progress through the last day its refund is
 *               due, then moves to Older by itself; where no day is known it stays until somebody closes it out.
 *
 * THE TRUTH IS THE AGREEMENTS APP. It is read only through the platform's verbs, as the signed-in person (ZJOB_Order_Gate). The
 * list is placed with nobody signed in, when those verbs answer nobody, so what a signed-in read saw last is kept.
 *
 * WHO WRITES IT: ZJOB_Order_Gate::for_project() after somebody's read (an opened Project, an order, My next), and the
 * agreements app's own word to its staff that a customer cancelled, so a cancellation is known the same minute. A read that was
 * denied or failed says nothing and changes nothing; an account in Privacy View changes nothing. A change places the Project again.
 *
 * Never a name, an amount, a signature or the customer's link.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-zjob-project-marks.php';

class ZJOB_Part_Agreement {

	const SIGNED    = 'signed';
	const CANCELLED = 'cancelled';

	/** What nothing to go by is kept as. */
	const NOTHING = array( 'state' => '', 'via' => '', 'on' => '', 'refund_by' => '' );

	/** @var array<string,string> what this request has already kept of each Project */
	private static $kept = array();

	public static function init(): void {
		// Nothing to hook: the order gate calls remember(), and My next, the list and the progress bar read what is kept.
	}

	public static function flush_memo(): void {
		self::$kept = array();
	}

	/** The site's day of a UTC time as the agreements app gives it, '' for none. PURE apart from the time zone. */
	private static function day_of( string $iso ): string {
		try {
			return '' === trim( $iso ) ? '' : ( new DateTimeImmutable( $iso, new DateTimeZone( 'UTC' ) ) )->setTimezone( function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) )->format( 'Y-m-d' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	private static function via( $v ): string {
		return in_array( $v, array( 'online', 'paper' ), true ) ? $v : '';
	}

	/** Is this read a signature that still stands? */
	private static function stands( array $r ): bool {
		$state = (string) ( $r['state'] ?? '' );
		return self::CANCELLED !== $state && ( true === ( $r['ok_to_order'] ?? null ) || ! empty( $r['change_pending'] ) || in_array( $state, array( 'signed', 'change_pending', 'window_closed' ), true ) );
	}

	/**
	 * What a Project's agreements add up to: { state, via, on, refund_by }. PURE apart from the time zone.
	 *
	 * The order gate holds a Project on any cancelled estimate. For where it stands, another estimate's signature that still
	 * stands is sold work (a second sale after the first was cancelled), so the Project is signed and not cancelled.
	 *
	 * @param array      $reads ZJOB_Order_Gate::read()'s answers
	 * @param array|null $gate  ZJOB_Order_Gate::decide()'s answer
	 */
	public static function summarize( array $reads, ?array $gate ): array {
		$best = null;
		foreach ( $reads as $r ) {
			if ( self::stands( $r ) && ( null === $best || (string) ( $r['signed_at'] ?? '' ) > (string) ( $best['signed_at'] ?? '' ) ) ) {
				$best = $r;
			}
		}
		if ( $best ) {
			return array( 'state' => self::SIGNED, 'via' => self::via( $best['signed_via'] ?? '' ), 'on' => self::day_of( (string) ( $best['signed_at'] ?? '' ) ), 'refund_by' => '' );
		}
		$off = null;
		foreach ( null !== $gate && empty( $gate['ok_to_order'] ) && self::CANCELLED === (string) ( $gate['state'] ?? '' ) ? $reads : array() as $r ) {
			// Of two that were cancelled, the one whose refund is due last: until then somebody has something to do.
			if ( self::CANCELLED === (string) ( $r['state'] ?? '' ) && ( null === $off || (string) ( $r['refund_by'] ?? '' ) > (string) ( $off['refund_by'] ?? '' ) ) ) {
				$off = $r;
			}
		}
		return $off ? array( 'state' => self::CANCELLED, 'via' => self::via( $off['signed_via'] ?? '' ), 'on' => ZJOB_Project_Marks::day( $off['cancelled_on'] ?? '' ), 'refund_by' => ZJOB_Project_Marks::day( $off['refund_by'] ?? '' ) ) : self::NOTHING;
	}

	/**
	 * Keep what a signed-in read saw, or what the agreements app said. Writes only a change. A cancellation whose day nobody
	 * said has the day it was first heard of. Never throws.
	 *
	 * @param array $sum summarize()'s answer
	 */
	public static function remember( string $project_id, array $sum ): void {
		if ( '' === $project_id || ! ZJOB_Project_Marks::ready() || ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) ) {
			return;
		}
		try {
			$sum += self::NOTHING;
			$key  = implode( '|', array( $sum['state'], $sum['via'], $sum['on'], $sum['refund_by'] ) );
			if ( ! in_array( $sum['state'], array( '', self::SIGNED, self::CANCELLED ), true ) || ( self::$kept[ $project_id ] ?? null ) === $key ) {
				return;
			}
			$all = ZJOB_Project_Marks::rows( array( $project_id ) );
			if ( null === $all ) {
				return; // what is kept could not be read
			}
			self::$kept[ $project_id ] = $key;
			$was = $all[ $project_id ] ?? ZJOB_Project_Marks::NONE;
			$on  = $sum['on'];
			$due = $sum['refund_by'];
			if ( self::CANCELLED === $sum['state'] && self::CANCELLED === $was['agr_state'] ) {
				$on  = '' !== $on ? $on : $was['agr_on'];
				$due = '' !== $due ? $due : $was['agr_refund_by'];
			}
			$on = self::CANCELLED === $sum['state'] && '' === $on ? (string) current_time( 'Y-m-d' ) : $on;
			if ( array( $was['agr_state'], $was['agr_via'], $was['agr_on'], $was['agr_refund_by'] ) === array( $sum['state'], $sum['via'], $on, $due ) ) {
				return;
			}
			ZJOB_Project_Marks::keep_agreement( $project_id, array( 'agr_state' => $sum['state'], 'agr_via' => $sum['via'], 'agr_on' => '' !== $on ? $on : null, 'agr_refund_by' => '' !== $due ? $due : null )
				+ ( $was['agr_state'] !== $sum['state'] ? array( 'agr_seen_at' => current_time( 'mysql', true ) ) : array() ) );
			if ( class_exists( 'ZJOB_Part_Stage' ) ) {
				ZJOB_Part_Stage::soon( $project_id );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: what a Project\'s agreement says could not be kept (' . get_class( $e ) . ').' );
		}
	}

	/** What somebody has to do about a cancellation, with the last day where one is known. */
	public static function refund_words( string $refund_by ): string {
		$day = '' !== $refund_by && class_exists( 'ZJOB_Order_Gate' ) ? ZJOB_Order_Gate::day( $refund_by ) : '';
		return '' === $day ? __( 'Refund everything the customer paid, the deposit included', 'zorderz' )
			/* translators: %s: a day such as "Tuesday, November 10" */
			: sprintf( __( 'Refund everything the customer paid, the deposit included, by %s', 'zorderz' ), $day );
	}
}
