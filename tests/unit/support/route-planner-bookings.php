<?php
/**
 * Bookings for the Route Planner's standalone scripts: rows of a trailer or a drop of signs booked ahead, and, only where
 * the parts of the app that book them are not there, stand-ins that answer what the logs ask of them.
 *
 * Load it after the app: a real ZRP_Book or ZRP_Sign_Find is always used.
 *
 * @package Zorderz\Tests
 */

if ( ! class_exists( 'ZRP_Book' ) ) {
	/** A trailer booked ahead: dropped off by whoever tows it, from a day before, unless it is still out somewhere. */
	class ZRP_Book {
		const DROP_EARLY_S = 86400;
		public static $busy = false;
		public static $locks = array();
		public static function ready() { return true; }
		public static function lock( $name, $wait = 5 ) { self::$locks[] = '+' . $name; return ! self::$busy; }
		public static function held( $name ) { return false; }
		public static function unlock( $name ) { self::$locks[] = '-' . $name; }
		public static function shape( array $p, array $it, $viewer, $full ) {
			return array_merge( $it, array( 'status' => 'planned', 'section' => 'coming', 'where' => $p['plan_where'], 'city' => $p['plan_city'], 'can' => array( 'act' => ZRP_Mkt::acts( $p, $viewer ) ) ) );
		}
		public static function off_plan_m( array $p ) { return null; }
		public static function my_next( array $p, $uid ) { return null; }
		public static function cap_due( array $p, $placed, $due, $why ) {
			$stay = ZRP_Mkt::ts( $p['plan_due'] ?? null ) - ZRP_Mkt::ts( $p['plan_at'] ?? null );
			return $stay > 0 && $placed + $stay < $due ? array( $placed + $stay, 'booked' ) : array( $due, $why );
		}
		private static function others( $trailer, $not ) {
			global $wpdb;
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM wp_zrp_placements WHERE kind = 'trailer' AND trailer = %s AND id <> %d AND state IN ( 'out', 'planned' ) ORDER BY id", $trailer, $not ), ARRAY_A );
		}
		public static function out_elsewhere( array $p ) {
			foreach ( self::others( $p['trailer'], $p['id'] ) as $r ) {
				if ( 'out' === $r['state'] && empty( $r['end_logged_at'] ) ) {
					return $r;
				}
			}
			return null;
		}
		public static function clash( $trailer, $a, $b, $not = 0, $before = 0 ) {
			foreach ( self::others( $trailer, $not ) as $r ) {
				$from = ZRP_Mkt::ts( 'out' === $r['state'] ? $r['placed_at'] : $r['plan_at'] );
				$to   = ZRP_Mkt::ts( 'out' === $r['state'] ? $r['due_at'] : $r['plan_due'] );
				if ( $a < max( $to, 'out' === $r['state'] ? ZRP_Mkt::now() + 1 : 0 ) && $from < $b ) {
					return $r;
				}
			}
			return null;
		}
		public static function clash_words( array $c, $key, $uid = null ) { return 'It is ' . ( 'out' === $c['state'] ? 'out' : 'booked' ) . ' then.'; }
		public static function drop_now( array $p, $uid, $own_write = false ) {
			global $wpdb;
			if ( 'planned' !== $p['state'] || ! ZRP_Mkt::acts( $p, $uid ) ) {
				return new WP_Error( 'not_booked', 'That is not a booking waiting to be dropped off.', array( 'status' => 409 ) );
			}
			if ( ! isset( ZRP_Mkt::trailers_for( (int) $p['user_id'] )[ $p['trailer'] ] ) ) {
				return new WP_Error( 'not_this_trailer', 'It is no longer one you may take.', array( 'status' => 409 ) );
			}
			if ( self::out_elsewhere( $p ) ) {
				return new WP_Error( 'still_out', 'It is out. It has to be picked up first.', array( 'status' => 409 ) );
			}
			$n = $wpdb->query( $wpdb->prepare( "UPDATE wp_zrp_placements SET state = 'out', created_at = %s, updated_at = %s WHERE id = %d AND state = 'planned'", ZRP_Mkt::utc(), ZRP_Mkt::utc(), $p['id'] ) );
			return $n ? ZRP_Mkt::get( $p['id'] ) : new WP_Error( 'changed', 'That booking changed meanwhile. Look again.', array( 'status' => 409 ) );
		}
	}
}

if ( ! class_exists( 'ZRP_Sign_Find' ) ) {
	/** A drop of signs booked ahead: its pins, each placed by a photo close to it. */
	class ZRP_Sign_Find {
		public static function planned( $pid ) {
			global $wpdb;
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM wp_zrp_signs WHERE placement_id = %d AND state = 'planned' ORDER BY n, id", (int) $pid ), ARRAY_A );
		}
		public static function pin_for( $pid, $lat, $lng ) {
			$best = null;
			foreach ( self::planned( $pid ) as $s ) {
				$d = ZRP_Mkt::dist( $lat, $lng, $s['plan_lat'], $s['plan_lng'] );
				if ( $d <= ( 'home' === $s['plan_kind'] ? 50 : 25 ) && ( ! $best || $d < $best[1] ) ) {
					$best = array( $s, $d );
				}
			}
			return $best ? $best[0] : null;
		}
		public static function no_pin_for( ...$a ) { return null; }
		public static function left_days( ...$a ) { return 0; }
		public static function near_home_pin( ...$a ) { return false; }
		public static function evening_passed( array $p ) { return false; }
		public static function asking( $pid ) { return 0; }
		public static function ask_words( $n ) { return ''; }
		public static function may_still_come( array $p ) { return false; }
		public static function no_took( $pid ) { return false; }
		public static function refused() { return array(); }
		public static function homes_off( $pid, $no = false ) { return array(); }
		public static function out_step( array $p, array $it ) { return null; }
		public static function pins_out( array $pins ) { return array_map( function ( $s ) { return array( 'id' => (int) $s['id'], 'n' => (int) $s['n'], 'where' => $s['plan_where'], 'city' => $s['plan_city'], 'days' => (int) $s['plan_days'], 'pin' => array( (float) $s['plan_lat'], (float) $s['plan_lng'] ) ); }, $pins ); }
	}
}

/** What is booked, written as a booking writes it. */
final class ZDZ_Test_Rpb {

	/** Straight into the table: it was booked before this request, so its history is not this one's. Its id. */
	private static function put( $table, array $row ) {
		global $wpdb;
		$wpdb->elsewhere( 'INSERT INTO ' . $table . ' ( ' . implode( ', ', array_keys( $row ) ) . ' ) VALUES ( ' . implode( ', ', array_map( function ( $v ) { return null === $v ? 'NULL' : "'" . str_replace( "'", "''", (string) $v ) . "'"; }, $row ) ) . ' )' );
		return (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . $table );
	}

	private static function row( array $more ) {
		$now = ZRP_Mkt::utc( ZRP_Mkt::now() - 2 * 86400 );
		return $more + array( 'state' => 'planned', 'plan_at' => ZRP_Mkt::utc( ZRP_Mkt::now() - 3600 ), 'plan_due' => ZRP_Mkt::utc( ZRP_Mkt::now() + 2 * 86400 ), 'plan_city' => 'Exampleton', 'plan_jur' => 'EX', 'booked_at' => $now, 'created_at' => $now, 'updated_at' => $now );
	}

	/** A trailer booked for $uid to tow to a point, open since an hour ago; the booking's id. */
	public static function trailer( $uid, $trailer, $lat, $lng, array $more = array() ) {
		return self::put( 'wp_zrp_placements', self::row( $more + array( 'kind' => 'trailer', 'trailer' => $trailer, 'user_id' => $uid, 'booked_by' => $uid, 'plan_lat' => $lat, 'plan_lng' => $lng, 'plan_where' => 'Example Pkwy & Model Rd', 'plan_hours' => 48, 'promoting' => 'Lamp repair' ) ) );
	}

	/** A drop of signs booked for $uid, one pin a point ([ lat, lng, 'home' or '' ]); started unless told not. Its id and its pins' ids. */
	public static function signs( $uid, array $points, $started = true ) {
		$at = $started ? array( 'state' => 'out', 'created_at' => ZRP_Mkt::utc( ZRP_Mkt::now() - 600 ) ) : array();
		$pid = self::put( 'wp_zrp_placements', self::row( $at + array( 'kind' => 'signs', 'user_id' => $uid, 'booked_by' => $uid, 'design' => 'yard', 'promoting' => 'Rug cleaning', 'plan_where' => 'Example Pkwy & Model Rd' ) ) );
		$pins = array();
		foreach ( $points as $i => $q ) {
			$home = 'home' === ( $q[2] ?? '' );
			$pins[] = self::put( 'wp_zrp_signs', array( 'placement_id' => $pid, 'n' => $i + 1, 'user_id' => $uid, 'state' => 'planned', 'design' => 'yard', 'promoting' => 'Rug cleaning', 'plan_lat' => $q[0], 'plan_lng' => $q[1], 'plan_where' => 'Example Pkwy & Model Rd', 'plan_city' => 'Exampleton', 'plan_days' => 14,
				'plan_kind' => $home ? 'home' : '', 'at_home' => $home ? 1 : 0, 'home_by' => $home ? 'pin' : 'auto', 'plan_project' => $home ? ZDZ_Test_Rpl::PROJECT : '', 'home_project' => $home ? ZDZ_Test_Rpl::PROJECT : '', 'created_at' => ZRP_Mkt::utc( ZRP_Mkt::now() - 86400 ), 'updated_at' => ZRP_Mkt::utc( ZRP_Mkt::now() - 86400 ) ) );
		}
		return array( $pid, $pins );
	}
}
