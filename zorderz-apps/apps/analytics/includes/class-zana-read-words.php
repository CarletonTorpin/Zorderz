<?php
/**
 * ZANA_Read_Words — what an app's lookup handed back, in words a person can read.
 *
 * Some lookups answer with a sentence of their own (`message`). Many hand back only what they found, because other apps
 * read them too: a list of appointments, how many of an item are on hand, counts for a month. The chat shows those as a
 * short list. Ids, colors, links and notes are never shown, and what this class does not know how to say stays unsaid ('').
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Read_Words {

	/** The most lines one lookup may show. */
	const LINES = 20;

	/** What a row of a list may show, in this order. */
	const SHOWN = array( 'install_day', 'date', 'day', 'title', 'name', 'first_name', 'outcome', 'initials', 'number', 'estimate_number', 'zip', 'place', 'town', 'work', 'kinds', 'products', 'zips', 'who' );

	/** The words for one lookup's answer; '' when there are none. */
	public static function of( array $r ): string {
		foreach ( array( 'message', 'answer', 'summary', 'text', 'sentence' ) as $k ) {
			if ( isset( $r[ $k ] ) && is_string( $r[ $k ] ) && '' !== trim( $r[ $k ] ) ) {
				return trim( $r[ $k ] );
			}
		}
		if ( isset( $r['found'] ) ) {
			return $r['found'] ? self::row( $r ) : __( 'Nothing was found.', 'zorderz' );
		}
		if ( empty( $r['success'] ) ) {
			return '';
		}
		$window = is_string( $r['window']['label'] ?? null ) ? $r['window']['label'] : '';
		$busy = isset( $r['busy_events'] ) && is_array( $r['busy_events'] );
		if ( $busy || ( isset( $r['events'] ) && is_array( $r['events'] ) ) ) {
			$who  = is_string( $r['target']['name'] ?? null ) ? $r['target']['name'] : '';
			$rows = array_map( array( __CLASS__, 'visit' ), $busy ? array_merge( $r['busy_events'], (array) ( $r['availability'] ?? array() ) ) : $r['events'] );
			/* translators: %s: a person's name */
			$none = '' !== $who ? sprintf( __( 'Nothing is on the calendar of %s.', 'zorderz' ), $who ) : __( 'Nothing is on the calendar.', 'zorderz' );
			return self::listed( $rows, $rows && '' !== $who ? trim( $who . ', ' . $window, ', ' ) : $window, $none );
		}
		if ( isset( $r['items'][0]['on_hand'] ) ) {
			return self::listed( array_map( static function ( $i ) {
				return trim( (string) ( $i['name'] ?? '' ) ) . ': ' . trim( (string) $i['on_hand'] . ' ' . (string) ( $i['unit'] ?? '' ) );
			}, $r['items'] ), '', '' );
		}
		$counts = self::counts( $r );
		if ( $counts ) {
			return self::listed( $counts, is_string( $r['month'] ?? null ) ? $r['month'] : '', '' );
		}
		foreach ( array( 'people', 'zones', 'cases', 'items' ) as $k ) {
			if ( isset( $r[ $k ] ) && is_array( $r[ $k ] ) ) {
				$rows = array_map( array( __CLASS__, 'row' ), array_filter( $r[ $k ], 'is_array' ) );
				if ( $rows && ! array_filter( $rows, 'strlen' ) ) {
					return '';
				}
				return self::listed( $rows, is_string( $r['zip'] ?? null ) ? $r['zip'] : '', __( 'Nothing was found.', 'zorderz' ) );
			}
		}
		return '';
	}

	/** Why a lookup did not work, when the app said it in a sentence (a code is for code). */
	public static function why( array $r ): string {
		$e = is_string( $r['error'] ?? null ) ? trim( $r['error'] ) : '';
		return preg_match( '/^\S+\s+\S+.*[.!?]$/u', $e ) ? $e : '';
	}

	private static function listed( array $rows, string $head, string $none ): string {
		$rows = array_values( array_filter( $rows, 'strlen' ) );
		if ( ! $rows ) {
			return trim( $none . ( '' !== $none && '' !== $head ? ' (' . $head . ')' : '' ) );
		}
		$out = '' !== $head ? $head . "\n" : '';
		foreach ( array_slice( $rows, 0, self::LINES ) as $row ) {
			$out .= '- ' . $row . "\n";
		}
		if ( count( $rows ) > self::LINES ) {
			/* translators: %d: how many more there are */
			$out .= '- ' . sprintf( __( 'and %d more', 'zorderz' ), count( $rows ) - self::LINES ) . "\n";
		}
		return rtrim( $out );
	}

	/** An appointment, or a stretch of time someone marked: when, what, whose, where. */
	private static function visit( $e ): string {
		$from = is_array( $e ) && is_string( $e['start_utc'] ?? null ) ? strtotime( $e['start_utc'] . ' UTC' ) : false;
		if ( ! $from ) {
			return '';
		}
		$to   = is_string( $e['end_utc'] ?? null ) ? strtotime( $e['end_utc'] . ' UTC' ) : false;
		$day  = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'D, M j' ) : 'D, M j';
		$time = (string) get_option( 'time_format', 'g:i a' );
		$when = self::at( $day, $from );
		if ( empty( $e['is_all_day'] ) ) {
			$when .= ' ' . self::at( $time, $from );
			if ( $to ) {
				$when .= ' – ' . ( self::at( 'Ymd', $to ) === self::at( 'Ymd', $from ) ? '' : self::at( $day, $to ) . ' ' ) . self::at( $time, $to );
			}
		}
		$words = array();
		foreach ( array( 'title', 'kind', 'note', 'owner_name', 'location' ) as $k ) {
			if ( isset( $e[ $k ] ) && is_scalar( $e[ $k ] ) && '' !== trim( (string) $e[ $k ] ) ) {
				$words[] = str_replace( '_', ' ', self::line( $e[ $k ] ) );
			}
		}
		return $when . ( $words ? ': ' . implode( ' · ', $words ) : '' );
	}

	/** A moment on the business's own clock. */
	private static function at( string $format, int $ts ): string {
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $ts ) : gmdate( $format, $ts );
	}

	/** Counts: a line for each number, under the words the app has for it when they are short, else its own name. */
	private static function counts( array $r ): array {
		$out = array();
		foreach ( $r as $group => $set ) {
			if ( ! is_array( $set ) || in_array( $group, array( 'window', 'definitions' ), true ) ) {
				continue;
			}
			foreach ( $set as $k => $n ) {
				if ( ! is_string( $k ) || ! ( is_int( $n ) || is_float( $n ) ) || preg_match( '/(?:^|_)(?:id|at|days?)$/', $k ) ) {
					continue;
				}
				$name  = ucfirst( str_replace( '_', ' ', $k ) );
				$out[] = ( 'counts' === $group ? $name : $name . ' (' . str_replace( '_', ' ', (string) $group ) . ')' ) . ': ' . $n;
			}
		}
		return $out;
	}

	private static function row( array $row ): string {
		$words = array();
		foreach ( self::SHOWN as $k ) {
			$v = $row[ $k ] ?? '';
			if ( is_array( $v ) ) {
				$v = array_filter( $v, 'is_scalar' );
				$v = implode( ', ', array_slice( $v, 0, 12 ) ) . ( count( $v ) > 12 ? ' …' : '' );
			}
			if ( is_scalar( $v ) && ! is_bool( $v ) && '' !== trim( (string) $v ) ) {
				$words[] = self::line( $v );
			}
		}
		return implode( ' · ', $words );
	}

	private static function line( $v ): string {
		return mb_substr( trim( (string) preg_replace( '/\s+/', ' ', (string) $v ) ), 0, 160 );
	}
}
