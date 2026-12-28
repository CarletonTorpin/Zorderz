<?php
/**
 * ZJOB_Part_Paper — the day the paperwork names, on a Project's card and on the opened Project.
 *
 * Shown only while no visit for the work is on the calendar: a booked day always wins. A card says it as a suggestion and
 * leaves out a day that has passed; the opened Project says what the paper named even then, as a day that has passed, with
 * the paper it was read from and what the CRM says beside it. It is never called scheduled.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Paper {

	public static function init(): void {
		ZJOB_Project_Parts::add( 'paper', array( 'detail' => array( __CLASS__, 'detail' ), 'cards' => array( __CLASS__, 'cards' ) ) );
	}

	/** Has this Project its day already, as far as this person may know? */
	private static function booked( string $pid, int $uid ): bool {
		return class_exists( 'Zjob_Install_Date' ) && Zjob_Install_Date::is_scheduled( Zjob_Install_Date::for_project( $pid, $uid ) );
	}

	/** "Thu Aug 18, 10 am · AB": the day, its time, and the initials of whoever is meant without a doubt. */
	private static function when( array $s ): string {
		$who = ZJOB_Visits::initials( $s['assignee_user_id'] );
		return ZJOB_Visits::day_time_words( $s['date'], $s['time'] ) . ( '' !== $who ? " \xC2\xB7 " . $who : '' );
	}

	/** [ project id => { line } ] for the cards of a list. */
	public static function cards( array $ids, int $uid ): array {
		$out = array();
		foreach ( class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::suggested_many( $ids ) : array() as $pid => $s ) {
			if ( ! $s['passed'] && ! self::booked( (string) $pid, $uid ) ) {
				/* translators: %s: a day, such as "Thu Aug 18, 10 am" */
				$out[ (string) $pid ] = array( 'line' => sprintf( __( 'Suggested: %s', 'zorderz' ), self::when( $s ) ) );
			}
		}
		return $out;
	}

	/** { title, when, passed, note, crm: string[] } or null when the paper names no day, or the work has one. */
	public static function detail( array $project, array $jobs, int $uid, array $visible ): ?array {
		unset( $jobs, $visible );
		$pid = (string) ( $project['id'] ?? '' );
		$s   = class_exists( 'ZJOB_Visits' ) ? ZJOB_Visits::suggested( $pid, $uid ) : null;
		if ( ! $s || self::booked( $pid, $uid ) ) {
			return null;
		}
		$done = in_array( (string) ( $project['state'] ?? '' ), array( 'completed', 'cancelled' ), true );
		return array(
			'title'  => $s['passed'] ? __( 'Paperwork named', 'zorderz' ) : __( 'Suggested', 'zorderz' ),
			'when'   => self::when( $s ),
			'passed' => $s['passed'],
			'note'   => $s['passed']
				/* translators: %s: a document, such as "estimate 1001" */
				? sprintf( $done ? __( 'From %s. That day has passed.', 'zorderz' ) : __( 'From %s. That day has passed, and nothing is on the calendar.', 'zorderz' ), $s['basis'] )
				/* translators: %s: a document, such as "estimate 1001" */
				: sprintf( __( 'From %s. Not on the calendar yet.', 'zorderz' ), $s['basis'] ),
			'crm'    => self::crm_lines( $s, (string) ( $project['customer_name'] ?? '' ) ),
		);
	}

	/** What the CRM says beside it, each a sentence: the customer's name where it is written otherwise, the day, whose lead it is. */
	private static function crm_lines( array $s, string $customer ): array {
		$c    = $s['crm'];
		$out  = array();
		$bare = static function ( string $n ): string {
			$n = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $n, ENT_QUOTES, 'UTF-8' ) ) );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $n, 'UTF-8' ) : strtolower( $n );
		};
		if ( '' !== $c['name'] && $bare( $c['name'] ) !== $bare( $customer ) ) {
			/* translators: %s: a customer's name */
			$out[] = sprintf( __( 'The CRM writes the name "%s".', 'zorderz' ), $c['name'] );
		}
		if ( 'yes' === $c['agrees'] ) {
			$out[] = __( 'The CRM has an activity on the same day.', 'zorderz' );
		} elseif ( 'no' === $c['agrees'] ) {
			/* translators: %s: a day */
			$out[] = sprintf( __( 'The CRM has an activity on %s.', 'zorderz' ), ZJOB_Visits::day_words( $c['date'] ) );
		}
		if ( '' !== $c['owner'] ) {
			/* translators: %s: a person's name */
			$out[] = sprintf( __( 'In the CRM the lead is %s\'s.', 'zorderz' ), $c['owner'] );
		}
		return $out;
	}
}
