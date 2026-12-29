<?php
/**
 * ZRP_Signs -- the yard signs the business owns, per design, and how many are free.
 *
 * Kept per design, not as one number, because designs differ by size and by what they promote. A design has a
 * name, the name on it (`brand`), what it promotes (from What we promote), how many are owned (blank: no limit, not counted), its width
 * and height in inches and whether that was measured, and on or off. Core ships none: an administrator adds them under
 * Zorderz -> Route Planner -> Yard signs, or an Identity Pack does (catalog.yml `marketing.sign_designs`). With no design
 * on the list, signs are still logged; they simply carry none.
 *
 * THE STOCK. A design's signs that are out, booked for a drop, or missing (Not there at pick-up, until an administrator
 * presses Replaced) are counted against what is owned; the rest are free. A log is never refused for it, because the
 * sign is already in the ground: the drop's card says when more are out than are owned.
 *
 * A sign logged without a design counts against the first design that is on, and Settings says how many do. The Privacy
 * View account's own test signs have their own tables, never touch the stock, and it is shown no stock at all.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Signs {

	const META_LAST = 'zrp_mkt_last_design';   // the design a person logged last
	const OPTION    = 'zrp_sign_designs';      // the designs, in Settings order
	const MAX       = 12;                      // designs kept
	const KEY_LEN   = 20;

	/** While a list is drawn (nothing is written), the count is read once per table. null: off. */
	public static $memo = null;

	/* ------------------------------------------------------------------ the designs */

	/**
	 * One design with every field checked and cut to size, or null without a key or a name. A width or height that is
	 * not given stays 0: not known, so no size is claimed for it. Pure.
	 */
	public static function clean( $key, $d ) {
		$key = substr( sanitize_key( (string) $key ), 0, self::KEY_LEN );
		if ( '' === $key || ! is_array( $d ) ) {
			return null;
		}
		$text = function ( $field, $max ) use ( $d ) {
			$v = $d[ $field ] ?? '';
			return is_scalar( $v ) ? mb_substr( trim( sanitize_text_field( (string) $v ) ), 0, $max ) : '';
		};
		$side = function ( $field ) use ( $d ) {
			$v = $d[ $field ] ?? 0;
			return is_numeric( $v ) && (float) $v > 0 ? max( 1.0, min( 120.0, round( (float) $v, 2 ) ) ) : 0.0;   // two decimals: whole centimetres stay whole
		};
		$name = $text( 'name', 60 );
		if ( '' === $name ) {
			return null;
		}
		$owned = $d['owned'] ?? null;
		return array(
			'key'      => $key,
			'name'     => $name,
			'brand'    => $text( 'brand', 40 ),
			'promotes' => $text( 'promotes', 120 ),
			'owned'    => is_numeric( $owned ) ? max( 0, min( 999, (int) $owned ) ) : null,
			'w_in'     => $side( 'w_in' ),
			'h_in'     => $side( 'h_in' ),
			'measured' => ! empty( $d['measured'] ),
			'active'   => ! array_key_exists( 'active', $d ) || ! empty( $d['active'] ),
		);
	}

	/** The designs, in Settings order: key => clean(). Empty until the business adds one. */
	public static function designs( $active_only = false ) {
		$rows = get_option( self::OPTION, array() );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $key => $d ) {
			$d = self::clean( $key, $d );
			if ( $d && ! isset( $out[ $d['key'] ] ) && count( $out ) < self::MAX ) {
				$out[ $d['key'] ] = $d;
			}
		}
		return $active_only ? array_filter( $out, function ( $d ) { return $d['active']; } ) : $out;
	}

	/** Designs as the option keeps them: every field checked, by key, at most MAX. Pure. */
	public static function to_keep( array $rows ) {
		$keep = array();
		foreach ( $rows as $key => $d ) {
			$d = self::clean( $key, $d );
			if ( $d && count( $keep ) < self::MAX ) {
				$key           = $d['key'];
				$d['owned']    = null === $d['owned'] ? '' : $d['owned'];
				$d['measured'] = $d['measured'] ? 1 : 0;
				$d['active']   = $d['active'] ? 1 : 0;
				unset( $d['key'] );
				$keep[ $key ]  = $d;
			}
		}
		return $keep;
	}

	/** A key for a new design, made from its name and unlike any key taken. The key never changes: every sign names one. Pure. */
	public static function key_for( $name, array $taken ) {
		$base = trim( substr( sanitize_key( preg_replace( '/[\s\-]+/', '_', trim( (string) $name ) ) ), 0, self::KEY_LEN ), '_' );
		$base = '' !== $base ? $base : 'design';
		$key  = $base;
		for ( $i = 2; isset( $taken[ $key ] ); $i++ ) {
			$key = substr( $base, 0, self::KEY_LEN - strlen( (string) $i ) - 1 ) . '_' . $i;
		}
		return $key;
	}

	/** The design a sign without one counts against: the first one on, else the first one, else ''. */
	public static function default_key() {
		$all = self::designs();
		$on  = array_filter( $all, function ( $d ) { return $d['active']; } );
		$use = $on ? $on : $all;
		return $use ? (string) array_keys( $use )[0] : '';
	}

	/* ------------------------------------------------------------------ its size */

	/** A design's area in square feet, unrounded; 0.0 when its size was not entered. For checking against a limit. */
	public static function area_exact( array $d ) {
		return (float) $d['w_in'] * (float) $d['h_in'] / 144;
	}

	/** A design's area in square feet, one decimal, for showing. */
	public static function area( array $d ) {
		return round( self::area_exact( $d ), 1 );
	}

	/** A number the business's way, without a trailing zero ("24", "17.5"). */
	private static function num( $v, $places = 1 ) {
		$v      = round( (float) $v, $places );
		$places = abs( $v - round( $v ) ) < 0.000001 ? 0 : $places;
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'number' )
			? ZDZ_Business_Profile::number( $v, $places )
			: number_format( $v, $places );
	}

	/** Centimetres and square metres, for a business that measures so. */
	public static function metric() {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'metric' ) && ZDZ_Business_Profile::metric();
	}

	/** "24 × 12 in, 2 sq ft (not measured yet)", or in centimetres; '' when its size was not entered. */
	public static function size_words( array $d ) {
		if ( (float) $d['w_in'] <= 0 || (float) $d['h_in'] <= 0 ) {
			return '';
		}
		if ( self::metric() ) {
			/* translators: 1: width, 2: height, 3: area */
			$s = sprintf( __( '%1$s × %2$s cm, %3$s m²', 'zorderz' ), self::num( $d['w_in'] * 2.54, 0 ), self::num( $d['h_in'] * 2.54, 0 ), self::num( self::area_exact( $d ) * 0.09290304, 2 ) );
		} else {
			/* translators: 1: width, 2: height, 3: area */
			$s = sprintf( __( '%1$s × %2$s in, %3$s sq ft', 'zorderz' ), self::num( $d['w_in'] ), self::num( $d['h_in'] ), self::num( self::area( $d ) ) );
		}
		return $d['measured'] ? $s : $s . ' ' . __( '(not measured yet)', 'zorderz' );
	}

	/* ------------------------------------------------------------------ the stock */

	/**
	 * Signs out, missing and booked, per design: key => [ out, missing, planned, no_design ]. no_design: of those out and
	 * missing, the ones logged without a design (or with one since taken off the list), counted here because this is the
	 * default design. A booked pin holds a sign only while its drop is booked or out.
	 */
	public static function counts() {
		global $wpdb;
		$t = ZRP_Mkt::t_sign();
		if ( null !== self::$memo && isset( self::$memo[ $t ] ) ) {
			return self::$memo[ $t ];
		}
		$out = array();
		foreach ( self::designs() as $k => $d ) {
			$out[ $k ] = array( 'out' => 0, 'missing' => 0, 'no_design' => 0, 'planned' => 0 );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- both table names come from ZRP_Mkt ($wpdb->prefix plus a constant); every value is a fixed word
		$rows = $wpdb->get_results(
			'SELECT s.design AS design, s.state AS state, COUNT(*) AS n FROM ' . $t . ' s JOIN ' . ZRP_Mkt::t_place() . " p ON p.id = s.placement_id
			WHERE p.state <> 'undone' AND ( s.state = 'out' OR ( s.state = 'planned' AND p.state IN ( 'planned', 'out' ) ) OR ( s.state = 'missing' AND s.replaced_at IS NULL ) )
			GROUP BY s.design, s.state",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$def = self::default_key();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$k      = (string) $r['design'];
			$no_design = ! isset( $out[ $k ] );
			$k      = $no_design ? $def : $k;
			if ( ! isset( $out[ $k ] ) ) {
				continue;   // the business keeps no designs: nothing to count against
			}
			$state = in_array( $r['state'], array( 'missing', 'planned' ), true ) ? $r['state'] : 'out';
			$out[ $k ][ $state ] += (int) $r['n'];
			if ( $no_design && 'planned' !== $state ) {
				$out[ $k ]['no_design'] += (int) $r['n'];
			}
		}
		if ( null !== self::$memo ) {
			self::$memo[ $t ] = $out;
		}
		return $out;
	}

	/**
	 * One design's stock, or every design's: owned (null: no limit), out, missing, planned, no_design, free (null with no
	 * limit), over (more out and missing than are owned). The Privacy View account is given no owned number.
	 */
	public static function stock( $key = null ) {
		$counts = self::counts();
		$all    = array();
		foreach ( self::designs() as $k => $d ) {
			$x         = $counts[ $k ] ?? array( 'out' => 0, 'missing' => 0, 'no_design' => 0, 'planned' => 0 );
			$owned     = ZRP_Mkt::$pv ? null : $d['owned'];
			$gone      = $x['out'] + $x['missing'];
			$all[ $k ] = array(
				'owned'   => $owned,
				'out'     => $x['out'],
				'missing' => $x['missing'],
				'no_design'  => $x['no_design'],
				'planned' => $x['planned'],
				'free'    => null === $owned ? null : max( 0, $owned - $gone - $x['planned'] ),
				'over'    => null !== $owned && $gone > $owned,
			);
		}
		return null === $key ? $all : ( $all[ $key ] ?? null );
	}

	/**
	 * The design for a new drop: the one asked for, if it is on; else this person's last one, if on; else the one with
	 * the most free (no limit counts as most), first in Settings order on a tie. '' when no design is on.
	 */
	public static function pick( $uid, $asked = '' ) {
		$on    = self::designs( true );
		$asked = sanitize_key( (string) $asked );
		if ( isset( $on[ $asked ] ) ) {
			return $asked;
		}
		$last = (string) get_user_meta( (int) $uid, self::META_LAST, true );
		if ( isset( $on[ $last ] ) ) {
			return $last;
		}
		$best  = '';
		$most  = -1;
		$stock = $on ? self::stock() : array();
		foreach ( array_keys( $on ) as $k ) {
			$free = null === ( $stock[ $k ]['free'] ?? null ) ? PHP_INT_MAX : (int) $stock[ $k ]['free'];
			if ( $free > $most ) {
				$most = $free;
				$best = (string) $k;
			}
		}
		return $best;
	}

	/** The line a drop's card shows for its design: its name, and how many of it are free. '' for a design not on the list. */
	public static function drop_words( $key ) {
		$d = self::designs()[ $key ] ?? null;
		if ( ! $d ) {
			return '';
		}
		$st = self::stock( $key );
		if ( ! $st || null === $st['owned'] ) {
			return $d['name'];
		}
		if ( $st['over'] ) {
			/* translators: 1: design name, 2: how many the business owns */
			return sprintf( __( '%1$s · more out than the %2$d we own: check the count in Settings', 'zorderz' ), $d['name'], $st['owned'] );
		}
		/* translators: 1: design name, 2: how many are free, 3: how many the business owns */
		return sprintf( __( '%1$s · %2$d of %3$d free', 'zorderz' ), $d['name'], $st['free'], $st['owned'] );
	}

	/**
	 * Replaced, pressed in Settings by the admin tier: the oldest missing sign of the design stops counting against it
	 * (for the default design, one logged without a design too). The row is kept, with when and by whom.
	 *
	 * @return int|WP_Error how many of the design are still missing
	 */
	public static function replaced( $key, $uid ) {
		global $wpdb;
		if ( ! zrp_user_is_admin( (int) $uid ) ) {
			return new WP_Error( 'forbidden', __( 'Only an owner or an administrator may mark a sign replaced.', 'zorderz' ) );
		}
		$key = sanitize_key( (string) $key );
		$all = self::designs();
		if ( ! isset( $all[ $key ] ) ) {
			return new WP_Error( 'unknown', __( 'That design is not on the list.', 'zorderz' ) );
		}
		$keys = array( $key );
		if ( self::default_key() === $key ) {
			$keys[] = '';
			foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT design FROM ' . ZRP_Mkt::t_sign() . " WHERE state = 'missing' AND replaced_at IS NULL" ) as $k ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_Mkt::t_sign() ($wpdb->prefix plus a constant); no values
				if ( '' !== (string) $k && ! isset( $all[ (string) $k ] ) ) {
					$keys[] = (string) $k;   // a design taken off the list since: its signs count against this one
				}
			}
		}
		$in  = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from ZRP_Mkt; $in is only "%s" placeholders, one per key
		$sid = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT s.id FROM ' . ZRP_Mkt::t_sign() . ' s JOIN ' . ZRP_Mkt::t_place() . " p ON p.id = s.placement_id
			WHERE p.state <> 'undone' AND s.state = 'missing' AND s.replaced_at IS NULL AND s.design IN ( {$in} ) ORDER BY s.back_at ASC, s.id ASC LIMIT 1",
			$keys
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $sid ) {
			/* translators: %s: design name */
			return new WP_Error( 'none', sprintf( __( 'No %s is missing.', 'zorderz' ), $all[ $key ]['name'] ) );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_sign() . ' SET replaced_at = %s, replaced_by = %d WHERE id = %d AND replaced_at IS NULL', ZRP_Mkt::utc(), (int) $uid, $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from ZRP_Mkt::t_sign(); every value is a placeholder
		return (int) ( self::stock( $key )['missing'] ?? 0 );
	}
}
