<?php
/**
 * ZDH_Walk_Rules -- when a school or a place of worship makes a street busy, as the business states it.
 *
 * The walk planner (assets/walks.js, busyAt()) moves a route away from a school at its drop-off and pick-up on a school
 * day, and scores a street beside a church down while it is busy. WHAT those hours and days are is different in every
 * place, so Core ships only a starting point (in walks.js: Monday to Friday, one wide drop-off and one wide pick-up for
 * every level, Sunday morning) and the business states its own here: on Zorderz -> Doorhangers, or in its Identity Pack
 * (rules.yml `canvassing.school_weekdays`, `.school_days_off`, `.school_hours`, `.worship_hours`).
 *
 * Kept in the option `zdh_walk_rules`, in the shape the planner reads (it is printed with the script as
 * window.ZDH_WALK_RULES). A key the business has not stated is not there, and the planner keeps its starting point:
 *
 *   weekdays  [1, 2, 3, 4, 5]                                  0 = Sunday
 *   closed    days without school, each one of
 *               { from: 'MM-DD', to: 'MM-DD' }                 every year, over the new year too
 *               { from: 'YYYY-MM-DD', to: 'YYYY-MM-DD' }       once
 *               { date: 'MM-DD', observed: 1 }                 every year; observed: a weekend's is kept Friday or Monday
 *               { date: 'YYYY-MM-DD' }                         once
 *               { month, nth, weekday, before, after }         the nth weekday of a month (-1 = last), days before and after
 *   hours     { E, M, H, O: [ [from, to], ... ] }              minutes after midnight; [] = this level is never busy
 *   worship   [ { weekday, from, to }, ... ]                   [] = never busy
 *
 * On the settings page each rule is one line of plain text, and the same line is accepted in a pack.
 *
 * @package Zorderz\Doorhangers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Walk_Rules {

	const OPTION = 'zdh_walk_rules';
	const LEVELS = array( 'elementary' => 'E', 'middle' => 'M', 'high' => 'H', 'other' => 'O' );
	const DAYS   = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );
	const MAX    = 60;   // rules of one sort

	/** What the business has stated (the option, then the filter `zdh_walk_rules`), checked; empty when it stated nothing. */
	public static function get() {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$raw = is_array( $raw ) ? $raw : array();
		if ( function_exists( 'apply_filters' ) ) {
			$f   = apply_filters( 'zdh_walk_rules', $raw );
			$raw = is_array( $f ) ? $f : $raw;
		}
		return self::clean( $raw );
	}

	/**
	 * Any of the accepted forms -> the stored shape. What cannot be read is left out and named in $refused
	 * ([ ['path' => 'closed.3', 'why' => words], ... ]).
	 */
	public static function clean( array $raw, &$refused = null ) {
		$refused = array();
		$out     = array();
		$each    = function ( $key, $read, $why ) use ( $raw, &$out, &$refused ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				return;
			}
			$list = is_array( $raw[ $key ] ) ? array_values( $raw[ $key ] ) : array( $raw[ $key ] );
			$got  = array();
			foreach ( array_slice( $list, 0, self::MAX ) as $i => $v ) {
				$r = call_user_func( $read, $v );
				if ( null === $r ) {
					$refused[] = array( 'path' => $key . '.' . ( $i + 1 ), 'why' => $why );
				} elseif ( ! in_array( $r, $got, true ) ) {
					$got[] = $r;
				}
			}
			if ( $got || array() === $raw[ $key ] ) {
				$out[ $key ] = $got;
			}
		};
		$each( 'weekdays', array( __CLASS__, 'weekday' ), __( 'A day of the week: Mon, Tue, Wed, Thu, Fri, Sat or Sun.', 'zorderz' ) );
		if ( isset( $out['weekdays'] ) ) {
			sort( $out['weekdays'] );
			if ( ! $out['weekdays'] ) {
				unset( $out['weekdays'] );   // no school day at all is said with days off, not with an empty week
			}
		}
		$each( 'closed', array( __CLASS__, 'day_off' ), __( 'A day off is written "07-01 to 08-20", "05-08 observed", "2026-10-13", "3rd Mon 01" or "4th Thu 11 -1 +1".', 'zorderz' ) );
		$each( 'worship', array( __CLASS__, 'worship_hours' ), __( 'Write a day and two 24-hour times: "Sun 08:00-13:00".', 'zorderz' ) );
		if ( isset( $raw['hours'] ) && is_array( $raw['hours'] ) ) {
			foreach ( $raw['hours'] as $level => $windows ) {
				$lv = self::LEVELS[ strtolower( trim( (string) $level ) ) ] ?? strtoupper( trim( (string) $level ) );
				if ( ! in_array( $lv, self::LEVELS, true ) ) {
					$refused[] = array( 'path' => 'hours.' . $level, 'why' => __( 'A level is elementary, middle, high or other.', 'zorderz' ) );
					continue;
				}
				$got = array();
				foreach ( is_array( $windows ) ? array_values( $windows ) : array( $windows ) as $i => $w ) {
					$r = self::window( $w );
					if ( $r ) {
						$got[] = $r;
					} else {
						$refused[] = array( 'path' => 'hours.' . $level . '.' . ( $i + 1 ), 'why' => __( 'Hours are two 24-hour times, the second later: "07:30-09:00".', 'zorderz' ) );
					}
				}
				if ( $got || array() === $windows ) {
					$out['hours'][ $lv ] = $got;
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------- one rule at a time */

	/** 'HH:MM' (24-hour), or minutes after midnight -> minutes, or null. 24:00 is the end of the day. */
	public static function minutes( $v ) {
		if ( is_int( $v ) || ( is_float( $v ) && floor( $v ) === $v ) ) {
			return $v >= 0 && $v <= 1440 ? (int) $v : null;
		}
		if ( ! is_string( $v ) || ! preg_match( '/^\s*(\d{1,2}):(\d{2})\s*$/', $v, $m ) || (int) $m[2] > 59 ) {
			return null;
		}
		$n = (int) $m[1] * 60 + (int) $m[2];
		return $n <= 1440 ? $n : null;
	}

	/** '07:30-09:00' or [450, 540] -> [450, 540]; null when it is not two times in order. */
	public static function window( $v ) {
		$p = is_string( $v ) ? preg_split( '/\s*(?:-|to)\s*/i', trim( $v ) ) : ( is_array( $v ) ? array_values( $v ) : array() );
		if ( 2 !== count( $p ) ) {
			return null;
		}
		$a = self::minutes( $p[0] );
		$b = self::minutes( $p[1] );
		return null !== $a && null !== $b && $a < $b ? array( $a, $b ) : null;
	}

	/** 'Mon', 'monday' or 1 -> 1; null when it is not a day of the week. */
	public static function weekday( $v ) {
		if ( is_int( $v ) || ( is_string( $v ) && preg_match( '/^[0-6]$/', trim( $v ) ) ) ) {
			return (int) $v >= 0 && (int) $v <= 6 ? (int) $v : null;
		}
		$at = is_string( $v ) && preg_match( '/^[a-z]{3,9}$/i', trim( $v ) ) ? array_search( strtolower( substr( trim( $v ), 0, 3 ) ), self::DAYS, true ) : false;
		return false === $at ? null : (int) $at;
	}

	/** 'Sun 08:00-13:00' or { weekday, from, to } -> { weekday, from, to } in minutes, or null. */
	public static function worship_hours( $v ) {
		if ( is_string( $v ) ) {
			if ( ! preg_match( '/^\s*([a-z]+)\s+(.+)$/i', $v, $m ) ) {
				return null;
			}
			$v = array( 'weekday' => $m[1], 'window' => $m[2] );
		}
		if ( ! is_array( $v ) ) {
			return null;
		}
		$d = self::weekday( $v['weekday'] ?? null );
		$w = self::window( $v['window'] ?? array( $v['from'] ?? null, $v['to'] ?? null ) );
		return null !== $d && $w ? array( 'weekday' => $d, 'from' => $w[0], 'to' => $w[1] ) : null;
	}

	/** 'MM-DD' or 'YYYY-MM-DD' -> itself when it is a real day (29 February is, every year), else null. */
	private static function day( $v ) {
		if ( ! is_string( $v ) || ! preg_match( '/^\s*(?:(\d{4})-)?(\d{2})-(\d{2})\s*$/', $v, $m ) ) {
			return null;
		}
		return checkdate( (int) $m[2], (int) $m[3], '' === $m[1] ? 2000 : (int) $m[1] ) ? trim( $v ) : null;
	}

	/** One day off, as a line of text or as named values -> the stored rule, or null. */
	public static function day_off( $v ) {
		if ( is_string( $v ) ) {
			$v = self::day_off_from_text( trim( (string) preg_replace( '/\s+/', ' ', $v ) ) );
		}
		if ( ! is_array( $v ) ) {
			return null;
		}
		if ( isset( $v['month'] ) ) {
			$nth = $v['nth'] ?? null;
			$nth = is_string( $nth ) && 'last' === strtolower( trim( $nth ) ) ? -1 : ( is_numeric( $nth ) ? (int) $nth : 0 );
			$wd  = self::weekday( $v['weekday'] ?? null );
			$mo  = is_numeric( $v['month'] ) ? (int) $v['month'] : 0;
			if ( null === $wd || $mo < 1 || $mo > 12 || ! ( -1 === $nth || ( $nth >= 1 && $nth <= 5 ) ) ) {
				return null;
			}
			$rule = array( 'month' => $mo, 'nth' => $nth, 'weekday' => $wd );
			foreach ( array( 'before', 'after' ) as $k ) {
				$n = isset( $v[ $k ] ) && is_numeric( $v[ $k ] ) ? max( 0, min( 14, (int) $v[ $k ] ) ) : 0;
				if ( $n ) {
					$rule[ $k ] = $n;
				}
			}
			return $rule;
		}
		if ( isset( $v['date'] ) ) {
			$d = self::day( $v['date'] );
			if ( null === $d ) {
				return null;
			}
			return ! empty( $v['observed'] ) && 5 === strlen( $d ) ? array( 'date' => $d, 'observed' => 1 ) : array( 'date' => $d );
		}
		$a = self::day( $v['from'] ?? null );
		$b = self::day( $v['to'] ?? null );
		if ( null === $a || null === $b || strlen( $a ) !== strlen( $b ) || ( 10 === strlen( $a ) && $a > $b ) ) {
			return null;
		}
		return array( 'from' => $a, 'to' => $b );
	}

	private static function day_off_from_text( $t ) {
		if ( preg_match( '/^([\d-]+) to ([\d-]+)$/i', $t, $m ) ) {
			return array( 'from' => $m[1], 'to' => $m[2] );
		}
		if ( preg_match( '/^([\d-]+)( observed)?$/i', $t, $m ) ) {
			return array( 'date' => $m[1], 'observed' => ! empty( $m[2] ) );
		}
		if ( preg_match( '/^(last|([1-5])(?:st|nd|rd|th)) ([a-z]+) (\d{1,2})(?: -(\d{1,2}))?(?: \+(\d{1,2}))?$/i', $t, $m ) ) {
			return array( 'nth' => '' !== $m[2] ? (int) $m[2] : -1, 'weekday' => $m[3], 'month' => (int) $m[4], 'before' => (int) ( $m[5] ?? 0 ), 'after' => (int) ( $m[6] ?? 0 ) );
		}
		return null;
	}

	/* ------------------------------------------------------- is this a school day */

	/**
	 * Is a day ('YYYY-MM-DD') a school day by the rules in force? What schoolDay() in assets/walks.js answers in the page: a
	 * weekday the business states (Monday to Friday until it states others) that is not one of its days off. A day off
	 * nobody stated counts as a school day. $rules: get() read once by a caller that asks about many days.
	 */
	public static function is_school_day( $date, $rules = null ) {
		$day = self::day_parts( $date );
		if ( ! $day ) {
			return false;
		}
		$rules = is_array( $rules ) ? $rules : self::get();
		if ( ! in_array( $day['wd'], $rules['weekdays'] ?? array( 1, 2, 3, 4, 5 ), true ) ) {
			return false;
		}
		foreach ( (array) ( $rules['closed'] ?? array() ) as $r ) {
			if ( is_array( $r ) && self::off_by( $r, $day ) ) {
				return false;
			}
		}
		return true;
	}

	/** 'YYYY-MM-DD' -> its year, month, day, number of days since 1970 and weekday (0 = Sunday); null when it is no day. */
	private static function day_parts( $date ) {
		if ( ! is_string( $date ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$n = self::day_number( (int) $m[1], (int) $m[2], (int) $m[3] );
		return array( 'y' => (int) $m[1], 'md' => (int) $m[2] * 100 + (int) $m[3], 'n' => $n, 'wd' => self::weekday_of( $n ) );
	}

	private static function day_number( $y, $mo, $d ) {
		return (int) floor( gmmktime( 12, 0, 0, $mo, $d, $y ) / 86400 );
	}

	/** The weekday of a day number (1 January 1970 was a Thursday). */
	private static function weekday_of( $n ) {
		return ( ( $n + 4 ) % 7 + 7 ) % 7;
	}

	/** Is a day one of a stored rule's days off (day_off())? */
	private static function off_by( array $r, array $day ) {
		if ( isset( $r['month'] ) ) {
			// the nth weekday of a month, with days before and after it; the year before and after too, for one near New Year
			foreach ( array( $day['y'] - 1, $day['y'], $day['y'] + 1 ) as $y ) {
				$mo = (int) $r['month'];
				if ( $r['nth'] > 0 ) {
					$d = 1 + ( $r['weekday'] - self::weekday_of( self::day_number( $y, $mo, 1 ) ) + 7 ) % 7 + ( $r['nth'] - 1 ) * 7;
					if ( ! checkdate( $mo, $d, $y ) ) {
						continue;   // a month without a fifth one
					}
				} else {
					$last = (int) gmdate( 't', gmmktime( 12, 0, 0, $mo, 1, $y ) );
					$d    = $last - ( self::weekday_of( self::day_number( $y, $mo, $last ) ) - $r['weekday'] + 7 ) % 7;
				}
				$n = self::day_number( $y, $mo, $d );
				if ( $day['n'] >= $n - (int) ( $r['before'] ?? 0 ) && $day['n'] <= $n + (int) ( $r['after'] ?? 0 ) ) {
					return true;
				}
			}
			return false;
		}
		if ( isset( $r['date'] ) ) {
			$once = self::day_parts( $r['date'] );
			if ( $once ) {
				return $once['n'] === $day['n'];
			}
			list( $mo, $d ) = array_map( 'intval', explode( '-', $r['date'] ) + array( 0, 0 ) );
			foreach ( array( $day['y'] - 1, $day['y'], $day['y'] + 1 ) as $y ) {
				if ( ! checkdate( $mo, $d, $y ) ) {
					continue;
				}
				$n  = self::day_number( $y, $mo, $d );
				$wd = self::weekday_of( $n );
				if ( $day['n'] === $n || ( ! empty( $r['observed'] ) && ( ( 6 === $wd && $day['n'] === $n - 1 ) || ( 0 === $wd && $day['n'] === $n + 1 ) ) ) ) {
					return true;
				}
			}
			return false;
		}
		$a = self::day_parts( $r['from'] ?? '' );
		$b = self::day_parts( $r['to'] ?? '' );
		if ( $a && $b ) {
			return $day['n'] >= $a['n'] && $day['n'] <= $b['n'];
		}
		$from = (int) str_replace( '-', '', (string) ( $r['from'] ?? '' ) );
		$to   = (int) str_replace( '-', '', (string) ( $r['to'] ?? '' ) );
		if ( $from <= 0 || $to <= 0 ) {
			return false;
		}
		return $from <= $to ? $day['md'] >= $from && $day['md'] <= $to : $day['md'] >= $from || $day['md'] <= $to;
	}

	/* ------------------------------------------------------- the settings page: one line a rule */

	private static function hm( $min ) {
		return sprintf( '%02d:%02d', intdiv( (int) $min, 60 ), (int) $min % 60 );
	}

	private static function windows_text( array $windows ) {
		return $windows ? implode( ', ', array_map( function ( $w ) { return self::hm( $w[0] ) . '-' . self::hm( $w[1] ); }, $windows ) ) : 'none';
	}

	/** The stated rules of one sort ('weekdays', 'closed', 'hours', 'worship') as the settings page writes them; '' = not stated. */
	public static function text( $key, array $rules ) {
		if ( ! isset( $rules[ $key ] ) ) {
			return '';
		}
		$r = $rules[ $key ];
		if ( 'weekdays' === $key ) {
			return implode( ', ', array_map( function ( $d ) { return ucfirst( self::DAYS[ $d ] ); }, $r ) );
		}
		if ( 'hours' === $key ) {
			$names = array_flip( self::LEVELS );
			return implode( "\n", array_map( function ( $lv ) use ( $r, $names ) { return $names[ $lv ] . ' ' . self::windows_text( $r[ $lv ] ); }, array_keys( $r ) ) );
		}
		if ( ! $r ) {
			return 'none';
		}
		if ( 'worship' === $key ) {
			return implode( "\n", array_map( function ( $w ) { return ucfirst( self::DAYS[ $w['weekday'] ] ) . ' ' . self::windows_text( array( array( $w['from'], $w['to'] ) ) ); }, $r ) );
		}
		return implode( "\n", array_map( function ( $o ) {
			if ( isset( $o['month'] ) ) {
				$suffix = array( 1 => 'st', 2 => 'nd', 3 => 'rd' );
				return ( -1 === $o['nth'] ? 'last' : $o['nth'] . ( $suffix[ $o['nth'] ] ?? 'th' ) ) . ' ' . ucfirst( self::DAYS[ $o['weekday'] ] ) . ' ' . sprintf( '%02d', $o['month'] )
					. ( empty( $o['before'] ) ? '' : ' -' . $o['before'] ) . ( empty( $o['after'] ) ? '' : ' +' . $o['after'] );
			}
			return isset( $o['date'] ) ? $o['date'] . ( empty( $o['observed'] ) ? '' : ' observed' ) : $o['from'] . ' to ' . $o['to'];
		}, $r ) );
	}

	/** The settings page's boxes -> what clean() reads. An empty box says nothing; "none" says there are none. */
	public static function from_text( array $in ) {
		$lines = function ( $t ) { return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $t ) ), 'strlen' ) ); };
		$none  = function ( array $l ) { return array( 'none' ) === array_map( 'strtolower', $l ); };
		$out   = array();
		$w     = array_values( array_filter( preg_split( '/[\s,;]+/', (string) ( $in['weekdays_text'] ?? '' ) ), 'strlen' ) );
		if ( $w ) {
			$out['weekdays'] = $w;
		}
		foreach ( array( 'closed' => 'closed_text', 'worship' => 'worship_text' ) as $k => $box ) {
			$l = $lines( $in[ $box ] ?? '' );
			if ( $l ) {
				$out[ $k ] = $none( $l ) ? array() : $l;
			}
		}
		foreach ( $lines( $in['hours_text'] ?? '' ) as $l ) {
			if ( preg_match( '/^([a-z]+)[\s:]+(.+)$/i', $l, $m ) ) {
				$out['hours'][ $m[1] ] = 'none' === strtolower( trim( $m[2] ) ) ? array() : array_values( array_filter( array_map( 'trim', explode( ',', $m[2] ) ), 'strlen' ) );
			} else {
				$out['hours'][ $l ] = array( '' );   // named, and refused by clean()
			}
		}
		return $out;
	}

	/** register_setting's sanitizer: the page's boxes, or the stored shape from a pack or a script. What cannot be read is said. */
	public static function sanitize_input( $in ) {
		if ( ! is_array( $in ) ) {
			return self::get();
		}
		$from_page = (bool) array_intersect( array( 'weekdays_text', 'closed_text', 'hours_text', 'worship_text' ), array_keys( $in ) );
		$out       = self::clean( $from_page ? self::from_text( $in ) : $in, $refused );
		if ( $from_page && $refused && function_exists( 'add_settings_error' ) ) {
			foreach ( array_slice( $refused, 0, 8 ) as $i => $r ) {
				/* translators: 1: which rule, 2: how to write one */
				add_settings_error( self::OPTION, 'zdh_rule_' . $i, sprintf( __( 'School hours: rule %1$s could not be read and was left out. %2$s', 'zorderz' ), esc_html( $r['path'] ), $r['why'] ) );
			}
		}
		return $out;
	}

	/** The line printed before the planner's script; '' when the business has stated nothing. */
	public static function inline_script() {
		$r = self::get();
		if ( ! $r ) {
			return '';
		}
		if ( isset( $r['hours'] ) ) {
			$r['hours'] = (object) $r['hours'];
		}
		return 'window.ZDH_WALK_RULES=' . wp_json_encode( $r, JSON_HEX_TAG | JSON_HEX_AMP ) . ';';
	}
}
