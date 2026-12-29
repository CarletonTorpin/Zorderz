<?php
/**
 * ZRO_Vehicles_Pack — the company's vehicles in an Identity Pack: org.yml `team_roles`.
 *
 *   team_roles:
 *     driving_ability: drive_the_truck   # the ability (its key in Team Roles) that decides who may take a vehicle
 *                                        # nobody marked them for; it must be there and in use
 *     vehicles:
 *       - key: big_trailer               # optional: chosen here once and never changed (a-z, 0-9, _); marks and other
 *                                        # files name the vehicle by it. Without one it is made from the name
 *         kind: trailer                  # truck | van | car | trailer
 *         name: Big trailer
 *         brand: Example Co              # the name painted on it
 *         length_ft: 20                  # a trailer's length with its tongue, in feet; or length_m, in metres
 *         assigned_to: AE                # one person on the team, by initials; leave it out for nobody
 *         in_use: true                   # false: off the list
 *
 * A vehicle is matched by its key, else by its name, and only the values the pack names are changed. An entry that fails
 * a check is refused whole: a vehicle whose person can't be found is not added for everybody instead. People's marks for
 * vehicles are in parties.yml (`people[].team_roles.vehicles`, ZRO_Pack), applied after this.
 *
 * Revert puts each vehicle the pack changed back as it was, and takes out the ones it added, unless someone changed that
 * vehicle since; History keeps every step.
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`).
 *
 * @package Zorderz\TeamRoles
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRO_Vehicles_Pack {

	/** What the most recent apply wrote: vehicle key => entry, and the ability it chose. Revert compares with it. */
	const APPLIED_OPTION = 'zro_vehicles_pack_applied';

	const ENTRY_KEYS = array( 'key', 'kind', 'name', 'brand', 'length_ft', 'length_m', 'assigned_to', 'in_use' );

	/** The registry entry. */
	public static function consumer() {
		return array(
			'label'    => __( 'Company vehicles', 'zorderz' ),
			'files'    => array( 'org' ),
			'paths'    => array( 'org' => array( 'team_roles.vehicles', 'team_roles.driving_ability' ) ),
			'preview'  => array( __CLASS__, 'preview' ),
			'apply'    => array( __CLASS__, 'apply' ),
			'snapshot' => array( __CLASS__, 'snapshot' ),
			'restore'  => array( __CLASS__, 'restore' ),
		);
	}

	/**
	 * What the pack's org file says about vehicles, checked: { vehicles: [ key => { in, new, before, path } ], general:
	 * null | ability key, refused: [ {path, why} ], unconsumed: [ path ] }. Null when it says nothing about them.
	 */
	public static function plan( array $files ) {
		$tr = $files['org']['team_roles'] ?? null;
		if ( ! is_array( $tr ) || ( ! isset( $tr['vehicles'] ) && ! isset( $tr['driving_ability'] ) ) ) {
			return null;
		}
		$out  = array( 'vehicles' => array(), 'general' => null, 'refused' => array(), 'unconsumed' => array() );
		$no   = function ( $path, $why ) use ( &$out ) { $out['refused'][] = array( 'path' => $path, 'why' => $why ); };
		$team = array_map( function ( $p ) { return (int) $p['id']; }, zro_team() );
		$rows = $tr['vehicles'] ?? array();
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) ) {
			$no( 'team_roles.vehicles', __( 'Write the vehicles as a list, one entry each.', 'zorderz' ) );
			$rows = array();
		}
		$now   = ZRO_Vehicles::all();
		$names = array();
		foreach ( $now as $k => $v ) {
			$names[ strtolower( $v['name'] ) ] = $k;
		}
		$free = ZRO_Vehicles::MAX_COUNT - count( $now );
		foreach ( $rows as $i => $e ) {
			$name = is_array( $e ) && is_scalar( $e['name'] ?? null ) ? ZRO_DB::plain( (string) $e['name'], ZRO_Vehicles::MAX_NAME ) : '';
			$key  = is_array( $e ) && is_scalar( $e['key'] ?? null ) ? trim( (string) $e['key'] ) : '';
			$path = 'team_roles.vehicles.' . ( '' !== $key ? $key : ( '' !== $name ? $name : ( $i + 1 ) ) );
			if ( ! is_array( $e ) ) {
				$no( $path, __( 'A vehicle is a set of named values.', 'zorderz' ) );
				continue;
			}
			foreach ( array_diff( array_map( 'strval', array_keys( $e ) ), self::ENTRY_KEYS ) as $k ) {
				$out['unconsumed'][] = "$path.$k";
			}
			if ( '' !== $key && ! ZRO_Vehicles::key_ok( $key ) ) {
				$no( $path, __( 'A key is lower-case letters, digits and _, starts with a letter and has at most 40 characters.', 'zorderz' ) );
				continue;
			}
			$by_name = '' !== $name ? ( $names[ strtolower( $name ) ] ?? '' ) : '';
			$have    = '' !== $key ? ( isset( $now[ $key ] ) ? $key : '' ) : $by_name;
			if ( '' === $name && '' === $have ) {
				$no( $path, __( 'Give it a name.', 'zorderz' ) );
				continue;
			}
			if ( '' !== $by_name && $by_name !== $have ) {
				/* translators: %s: key of a vehicle */
				$no( $path, sprintf( __( 'Another vehicle here already has that name (its key is %s).', 'zorderz' ), $by_name ) );
				continue;
			}
			$in  = '' !== $name ? array( 'name' => $name ) : array();
			$why = self::read_values( $e, $in, $team );
			if ( '' !== $why ) {
				$no( $path, $why );
				continue;
			}
			$id = '' !== $have ? $have : ( '' !== $key ? $key : 'name:' . strtolower( $name ) ); // a new one with no key yet
			if ( isset( $out['vehicles'][ $id ] ) ) {
				$no( $path, __( 'This vehicle is in the file twice.', 'zorderz' ) );
				continue;
			}
			if ( '' === $have && --$free < 0 ) {
				$no( $path, __( 'The list is full.', 'zorderz' ) );
				continue;
			}
			if ( '' !== $name ) {
				$names[ strtolower( $name ) ] = $id;
			}
			$out['vehicles'][ $id ] = array( 'in' => $in, 'new' => '' === $have, 'key' => '' !== $have ? $have : $key, 'before' => '' !== $have ? $now[ $have ] : null, 'path' => $path );
		}
		if ( isset( $tr['driving_ability'] ) && '' !== $tr['driving_ability'] && array() !== $tr['driving_ability'] ) {
			$k = is_scalar( $tr['driving_ability'] ) ? trim( (string) $tr['driving_ability'] ) : '';
			$a = '' === $k ? null : ( class_exists( 'ZRO_Abilities_Pack' ) ? ZRO_Abilities_Pack::get_after( $k, $files ) : ZRO_Abilities::get( $k ) ); // one this pack adds counts
			if ( ! $a || 'item' === $a['group'] || ! empty( $a['retired'] ) ) {
				$no( 'team_roles.driving_ability', __( 'Team Roles has no such ability in use. Add it on the page, or under abilities in this file.', 'zorderz' ) );
			} else {
				$out['general'] = $a['key'];
			}
		}
		return $out;
	}

	/** Read one entry's values into $in as ZRO_Vehicles takes them. '' or why the entry is refused. */
	private static function read_values( array $e, array &$in, array $team ) {
		$said = function ( $k ) use ( $e ) { return array_key_exists( $k, $e ) && '' !== $e[ $k ] && null !== $e[ $k ] && array() !== $e[ $k ]; };
		if ( $said( 'kind' ) ) {
			$kind = is_scalar( $e['kind'] ) ? strtolower( trim( (string) $e['kind'] ) ) : '';
			if ( ! isset( ZRO_Vehicles::kinds()[ $kind ] ) ) {
				/* translators: %s: list of kinds */
				return sprintf( __( 'A vehicle\'s kind is one of: %s.', 'zorderz' ), implode( ', ', array_keys( ZRO_Vehicles::kinds() ) ) );
			}
			$in['kind'] = $kind;
		}
		if ( $said( 'brand' ) ) {
			$in['brand'] = is_scalar( $e['brand'] ) ? (string) $e['brand'] : '';
		}
		if ( $said( 'length_ft' ) || $said( 'length_m' ) ) {
			$l = $said( 'length_ft' ) ? $e['length_ft'] : $e['length_m'];
			$l = is_numeric( $l ) ? (float) $l / ( $said( 'length_ft' ) ? 1 : ZRO_Vehicles::FT_TO_M ) : -1;
			if ( $l < 0 || $l > ZRO_Vehicles::MAX_LENGTH_FT ) {
				return __( 'A trailer\'s length is a number, 0 to 80 feet (24 meters).', 'zorderz' );
			}
			$in['length_ft'] = (string) round( $l, 1 );
		}
		if ( $said( 'assigned_to' ) ) {
			$p = class_exists( 'ZDZ_Identity_Pack' ) ? ZDZ_Identity_Pack::person_id( $e['assigned_to'], $team ) : array( 'id' => 0, 'why' => '' );
			if ( ! $p['id'] ) {
				return trim( $p['why'] . ' ' . __( 'The vehicle is left out, so it is not open to everybody instead.', 'zorderz' ) );
			}
			$in['assigned_to'] = (int) $p['id'];
		}
		if ( $said( 'in_use' ) ) {
			if ( ! is_bool( $e['in_use'] ) ) {
				return __( 'in_use is true or false.', 'zorderz' );
			}
			$in['on'] = $e['in_use'];
		}
		return '';
	}

	/** The keys the site will have once the pack's org file is applied (ZRO_Pack checks marks for vehicles against them). */
	public static function keys_after( array $files ) {
		$plan = self::plan( $files );
		$keys = array_keys( ZRO_Vehicles::all() );
		foreach ( $plan ? $plan['vehicles'] : array() as $v ) {
			if ( '' !== $v['key'] ) {
				$keys[] = $v['key'];
			}
		}
		return array_values( array_unique( array_map( 'strval', $keys ) ) );
	}

	/** An entry as the preview shows it. */
	private static function show( array $v ) {
		$who  = $v['assigned_to'] ? get_userdata( (int) $v['assigned_to'] ) : null;
		$bits = array_filter( array( ZRO_Vehicles::kind_label( $v['kind'] ), $v['brand'], ZRO_Vehicles::length_words( $v['length_ft'] ) ), 'strlen' );
		return $v['name'] . ' (' . implode( ', ', $bits ) . ')'
			/* translators: %s: person */
			. ( $who ? '; ' . sprintf( __( 'assigned to %s', 'zorderz' ), $who->display_name ) : '' )
			. ( $v['on'] ? '' : '; ' . __( 'off the list', 'zorderz' ) );
	}

	/** The entry this row would leave behind. */
	private static function after( array $row ) {
		$base = $row['before'] ? $row['before'] : array( 'key' => '' !== $row['key'] ? $row['key'] : 'new', 'kind' => 'truck' );
		return ZRO_Vehicles::clean_row( array_merge( $base, $row['in'] ) );
	}

	public static function preview( array $files ) {
		$plan = self::plan( $files );
		if ( null === $plan ) {
			return array();
		}
		$rows = array();
		foreach ( $plan['vehicles'] as $v ) {
			$to = self::after( $v );
			if ( $to !== $v['before'] ) {
				$rows[] = array( 'file' => 'org', 'path' => $v['path'], 'from' => $v['before'] ? self::show( $v['before'] ) : __( '(not on the list)', 'zorderz' ), 'to' => self::show( $to ) );
			}
		}
		if ( null !== $plan['general'] && $plan['general'] !== ZRO_Vehicles::general_key() ) {
			$was    = ZRO_Vehicles::general_label();
			$rows[] = array( 'file' => 'org', 'path' => 'team_roles.driving_ability', 'from' => '' !== $was ? $was : __( '(none)', 'zorderz' ), 'to' => class_exists( 'ZRO_Abilities_Pack' ) ? ZRO_Abilities_Pack::get_after( $plan['general'], $files )['label'] : ZRO_Abilities::get( $plan['general'] )['label'] );
		}
		foreach ( $plan['refused'] as $r ) {
			$rows[] = array( 'file' => 'org', 'kind' => 'refused', 'path' => $r['path'], 'why' => $r['why'] );
		}
		foreach ( array_unique( $plan['unconsumed'] ) as $p ) {
			$rows[] = array( 'file' => 'org', 'kind' => 'unconsumed', 'path' => $p );
		}
		return $rows;
	}

	/** Before anything is written: each vehicle the pack changes, as it is now, and the ability chosen now (null: never chosen). */
	public static function snapshot( array $files = array(), $slug = '' ) {
		$plan = self::plan( $files );
		if ( null === $plan ) {
			return null;
		}
		$was = array();
		foreach ( $plan['vehicles'] as $v ) {
			if ( $v['before'] ) {
				$was[ $v['key'] ] = $v['before'];
			}
		}
		return array( 'vehicles' => $was, 'general' => get_option( ZRO_Vehicles::GENERAL_OPTION, null ) );
	}

	public static function apply( array $files, $slug = '' ) {
		$plan = self::plan( $files );
		if ( null === $plan ) {
			return array();
		}
		$by   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$did  = array( 'vehicles' => array(), 'general' => null );
		$msgs = array();
		$n    = 0;
		foreach ( $plan['vehicles'] as $v ) {
			$r = $v['new'] ? ZRO_Vehicles::add( $v['in'], $by, $v['key'], 'pack' ) : ZRO_Vehicles::edit( $v['key'], $v['in'], $by, 'pack' );
			if ( is_wp_error( $r ) ) {
				/* translators: 1: vehicle, 2: reason */
				$msgs[] = sprintf( __( 'Company vehicles: %1$s not set. %2$s', 'zorderz' ), $v['path'], $r->get_error_message() );
				continue;
			}
			if ( $r !== $v['before'] ) {
				$n++;
				$did['vehicles'][ $r['key'] ] = $r;
			}
		}
		if ( null !== $plan['general'] && $plan['general'] !== ZRO_Vehicles::general_key() ) {
			$did['general'] = ZRO_Vehicles::set_general( $plan['general'], $by, 'pack' );
			$n++;
		}
		update_option( self::APPLIED_OPTION, $did, false );
		/* translators: %d: number of changes */
		$msgs[] = sprintf( _n( 'Company vehicles: %d change.', 'Company vehicles: %d changes.', $n, 'zorderz' ), $n );
		foreach ( $plan['refused'] as $r ) {
			/* translators: 1: path, 2: reason */
			$msgs[] = sprintf( __( 'Company vehicles: %1$s refused. %2$s', 'zorderz' ), $r['path'], $r['why'] );
		}
		return $msgs;
	}

	/** Each vehicle the pack changed goes back, and what it added comes out, unless it changed since. */
	public static function restore( $kept ) {
		$did = get_option( self::APPLIED_OPTION, null );
		delete_option( self::APPLIED_OPTION );
		if ( ! is_array( $kept ) || ! is_array( $did ) ) {
			return array();
		}
		$by    = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$was   = is_array( $kept['vehicles'] ?? null ) ? $kept['vehicles'] : array();
		$back  = 0;
		$gone  = array();
		$moved = array();
		foreach ( is_array( $did['vehicles'] ?? null ) ? $did['vehicles'] : array() as $key => $wrote ) {
			$now = ZRO_Vehicles::get( $key );
			if ( $now !== $wrote ) {
				$moved[] = $now ? $now['name'] : (string) $key;
				continue;
			}
			if ( ! isset( $was[ $key ] ) ) {
				$gone[] = $key;
				continue;
			}
			$r     = ZRO_Vehicles::edit( $key, array_intersect_key( $was[ $key ], array_flip( array( 'kind', 'name', 'brand', 'length_ft', 'assigned_to', 'on' ) ) ), $by, 'pack' );
			$back += is_wp_error( $r ) ? 0 : 1;
			if ( is_wp_error( $r ) ) {
				$moved[] = $wrote['name'];
			}
		}
		$back += ZRO_Vehicles::drop( $gone, $by, 'taken out again (Identity Pack revert)' );
		if ( is_string( $did['general'] ?? null ) ) {
			if ( ZRO_Vehicles::general_key() !== $did['general'] ) {
				$moved[] = __( 'the ability that decides', 'zorderz' );
			} else {
				if ( is_string( $kept['general'] ?? null ) ) {
					update_option( ZRO_Vehicles::GENERAL_OPTION, $kept['general'], false );
				} else {
					delete_option( ZRO_Vehicles::GENERAL_OPTION );
				}
				ZRO_Vehicles::flush();
				$back++;
			}
		}
		/* translators: %d: number of changes */
		$msgs = array( sprintf( _n( '%d change put back.', '%d changes put back.', $back, 'zorderz' ), $back ) );
		if ( $moved ) {
			/* translators: %s: list of vehicles */
			$msgs[] = sprintf( __( 'changed since the pack, so left as they are: %s.', 'zorderz' ), implode( ', ', array_unique( $moved ) ) );
		}
		return $msgs;
	}
}
