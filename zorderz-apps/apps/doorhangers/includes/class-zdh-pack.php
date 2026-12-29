<?php
/**
 * ZDH_Pack -- Doorhangers' part of an Identity Pack: where the business works, how it walks, and what its hanger offers.
 *
 *   territories.yml
 *     canvassing:
 *       default_area: { city: "", state: "", county: "" }
 *       map_center: "40.0, -100.0"
 *       places: [ "North Example", ... ]          # towns and neighbourhoods a typed address may end with
 *       address_source:                           # a regional map service (ZDH_Geo::clean_source)
 *         { label, base, path, layers, fields, bbox, road_kinds: { "3": major }, busy_classes: [ "A" ], busy_speed: 0 }
 *       hazard_layers: [ { url, fields: [ ... ], label, rank: [ ... ] } ]
 *       hazard_names: { zone: "Flood zone", event: "flood" }    # what the screen calls them
 *   rules.yml
 *     canvassing:
 *       revisit_days, auto_radius_m, walk_size, walk_rate, route_style, nav_voice
 *       map_key: [ "Green line = walked", "X = skipped" ]   # what the marks on its maps mean, for the reader
 *       pace: { drive_mph, drive_s, walk_mph, walk_s, acc_m, jump_m }
 *       school_weekdays: [ Mon, Tue, Wed, Thu, Fri ]
 *       school_days_off: [ "07-01 to 08-20", "05-08 observed", "3rd Mon 01" ]
 *       school_hours: { elementary: [ "07:30-09:00", "14:00-16:00" ], high: [ ... ] }
 *       worship_hours: [ "Sun 08:00-13:00" ]
 *   catalog.yml
 *     canvassing: { service: "", hanger_types: [ "Standard" ] }
 *
 * Every value goes through the check its own settings box uses; one that fails is refused with the reason and changes
 * nothing. A number outside its range is refused, never moved into it. Registered on the Identity Pack's consumer
 * registry (`zdz_identity_pack_consumers`), previewed, written and put back exactly by ZDZ_Identity_Pack::option_consumer().
 *
 * @package Zorderz\Doorhangers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDH_Pack {

	/** rules.yml `canvassing.<key>` => the setting it writes. */
	const NUMBERS = array(
		'revisit_days'   => 'revisit_days',
		'auto_radius_m'  => 'auto_radius_m',
		'walk_size'      => 'walk_size',
		'walk_rate'      => 'walk_rate',
		'pace.drive_mph' => 'pace_drive_mph',
		'pace.drive_s'   => 'pace_drive_s',
		'pace.walk_mph'  => 'pace_walk_mph',
		'pace.walk_s'    => 'pace_walk_s',
		'pace.acc_m'     => 'pace_acc_m',
		'pace.jump_m'    => 'pace_jump_m',
	);

	/** rules.yml `canvassing.<key>` => the key of ZDH_Walk_Rules it writes. */
	const TIMES = array(
		'school_weekdays' => 'weekdays',
		'school_days_off' => 'closed',
		'school_hours'    => 'hours',
		'worship_hours'   => 'worship',
	);

	public static function register( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) || ! method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			return $consumers;
		}
		$label = __( 'Doorhangers', 'zorderz' );
		$under = function ( array $keys ) { return array_map( function ( $k ) { return 'canvassing.' . $k; }, $keys ); };
		$consumers['doorhangers-area']  = ZDZ_Identity_Pack::option_consumer( $label, 'territories', $under( array( 'default_area', 'map_center', 'places', 'address_source', 'hazard_layers', 'hazard_names' ) ), array( __CLASS__, 'plan_area' ) );
		$consumers['doorhangers-rules'] = ZDZ_Identity_Pack::option_consumer( $label, 'rules', $under( array_merge( array_keys( self::NUMBERS ), array( 'route_style', 'nav_voice', 'map_key' ), array_keys( self::TIMES ) ) ), array( __CLASS__, 'plan_rules' ) );
		$consumers['doorhangers-offer'] = ZDZ_Identity_Pack::option_consumer( $label, 'catalog', $under( array( 'service', 'hanger_types' ) ), array( __CLASS__, 'plan_offer' ) );
		return $consumers;
	}

	private static function refuse( array &$plan, $path, $why ) {
		$plan['refused'][] = array( 'path' => $path, 'why' => $why );
	}

	/**
	 * Settings of the app, checked together by the settings page's own check (one may depend on another): a value it would
	 * change is refused, not moved. $rows: setting => [ pack path, value ].
	 */
	private static function plan_settings( array &$plan, array $rows, $why ) {
		$in = array();
		foreach ( $rows as $key => $r ) {
			if ( is_scalar( $r[1] ) ) {
				$in[ $key ] = $r[1];
			}
		}
		$checked = $in ? zdh_sanitize_settings( $in ) : array();
		foreach ( $rows as $key => $r ) {
			list( $path, $v ) = $r;
			$c = $checked[ $key ] ?? null;
			if ( isset( $in[ $key ] ) && ( is_numeric( $v ) && is_numeric( $c ) ? abs( (float) $v - (float) $c ) < 0.0001 : trim( (string) $v ) === (string) $c ) ) {
				ZDZ_Identity_Pack::plan_key( $plan, $path, 'zdh_settings', $key, $c );
			} else {
				self::refuse( $plan, $path, $why );
			}
		}
	}

	/** territories.yml: where the business works. */
	public static function plan_area( array $data ) {
		$plan = ZDZ_Identity_Pack::plan();
		foreach ( $data as $path => $v ) {
			switch ( substr( $path, strlen( 'canvassing.' ) ) ) {
				case 'default_area':
					foreach ( is_array( $v ) ? $v : array() as $k => $x ) {
						if ( in_array( $k, array( 'city', 'state', 'county' ), true ) && is_scalar( $x ) ) {
							self::plan_settings( $plan, array( 'default_' . $k => array( "$path.$k", (string) $x ) ), __( 'A place name, in plain text.', 'zorderz' ) );
						} else {
							self::refuse( $plan, "$path.$k", __( 'A default area is a city, a state and a county.', 'zorderz' ) );
						}
					}
					break;
				case 'map_center':
					$pt = zdh_parse_point( is_array( $v ) ? implode( ',', array_map( 'strval', array_filter( $v, 'is_scalar' ) ) ) : (string) $v );
					if ( $pt ) {
						ZDZ_Identity_Pack::plan_key( $plan, $path, 'zdh_settings', 'map_center', $pt[0] . ',' . $pt[1] );
					} else {
						self::refuse( $plan, $path, __( 'Write a latitude and a longitude: "40.0, -100.0".', 'zorderz' ) );
					}
					break;
				case 'places':
					$list = array_values( array_unique( array_filter( array_map( function ( $p ) { return is_scalar( $p ) ? trim( wp_strip_all_tags( (string) $p ) ) : ''; }, (array) $v ), 'strlen' ) ) );
					ZDZ_Identity_Pack::plan_option( $plan, $path, 'zdh_places', $list );
					break;
				case 'address_source':
					self::plan_source( $plan, $path, $v );
					break;
				case 'hazard_layers':
					$ok = array_values( array_filter( is_array( $v ) ? $v : array(), function ( $l ) {
						return is_array( $l ) && ! empty( $l['url'] ) && preg_match( '#^https://#', (string) $l['url'] ) && ! empty( $l['fields'] );
					} ) );
					if ( $ok && count( $ok ) === count( (array) $v ) ) {
						ZDZ_Identity_Pack::plan_option( $plan, $path, ZDH_Geo::HAZARD_OPTION, $ok );
					} else {
						self::refuse( $plan, $path, __( 'Each hazard layer needs an https address and the fields to read.', 'zorderz' ) );
					}
					break;
				case 'hazard_names':
					$ok = array();
					foreach ( is_array( $v ) ? $v : array( '?' => $v ) as $k => $x ) {
						if ( in_array( $k, array( 'zone', 'event' ), true ) && is_scalar( $x ) && '' !== trim( (string) $x ) && mb_strlen( trim( (string) $x ) ) <= 40 ) {
							$ok[ $k ] = trim( (string) $x );
						} else {
							self::refuse( $plan, "$path.$k", __( 'A name of at most 40 letters for the zone, and one for an event.', 'zorderz' ) );
						}
					}
					if ( $ok ) {
						ZDZ_Identity_Pack::plan_option( $plan, $path, ZDH_Geo::HAZARD_NAMES_OPTION, $ok );
					}
					break;
			}
		}
		return $plan;
	}

	/** The regional map service: what cannot be read in it is named, and nothing of it is written until all of it reads. */
	private static function plan_source( array &$plan, $path, $v ) {
		if ( ! is_array( $v ) ) {
			self::refuse( $plan, $path, __( 'An address source is a set of named values.', 'zorderz' ) );
			return;
		}
		$clean = ZDH_Geo::clean_source( $v );
		$bad   = array();
		if ( '' === $clean['base'] ) {
			$bad[] = 'base';
		}
		foreach ( array( 'layers', 'fields' ) as $k ) {
			foreach ( is_array( $v[ $k ] ?? null ) ? $v[ $k ] : array() as $name => $x ) {
				$have = $clean[ $k ][ $name ] ?? null;
				if ( 'layers' === $k ? ( '' !== (string) $x && $have !== $x ) : ( ! is_array( $x ) || array_diff_assoc( array_map( 'strval', $x ), (array) $have ) ) ) {
					$bad[] = $k . '.' . $name;
				}
			}
		}
		foreach ( is_array( $v['road_kinds'] ?? null ) ? $v['road_kinds'] : array() as $code => $kind ) {
			if ( ( $clean['road_kinds'][ strtoupper( trim( (string) $code ) ) ] ?? null ) !== $kind ) {
				$bad[] = 'road_kinds.' . $code;
			}
		}
		if ( ! empty( $v['bbox'] ) && ! $clean['bbox'] ) {
			$bad[] = 'bbox';
		}
		if ( $bad ) {
			/* translators: %s: the names of the values that could not be read */
			self::refuse( $plan, $path, sprintf( __( 'These could not be read, so the address source is left as it is: %s.', 'zorderz' ), implode( ', ', array_slice( $bad, 0, 12 ) ) ) );
			return;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZDH_Geo::SOURCE_OPTION, $clean );
	}

	/** rules.yml: how the business walks, and when its schools and places of worship are busy. */
	public static function plan_rules( array $data ) {
		$plan    = ZDZ_Identity_Pack::plan();
		$times   = array();
		$numbers = array();
		foreach ( $data as $path => $v ) {
			$key = substr( $path, strlen( 'canvassing.' ) );
			if ( isset( self::NUMBERS[ $key ] ) ) {
				$numbers[ self::NUMBERS[ $key ] ] = array( $path, $v );
			} elseif ( 'route_style' === $key ) {
				self::plan_settings( $plan, array( 'route_style' => array( $path, $v ) ), __( 'A route style is loop or street.', 'zorderz' ) );
			} elseif ( 'map_key' === $key ) {
				$lines = implode( "\n", array_filter( array_map( function ( $l ) { return is_scalar( $l ) ? trim( (string) $l ) : ''; }, (array) $v ), 'strlen' ) );
				self::plan_settings( $plan, array( 'paper_key' => array( $path, $lines ) ), __( 'Lines of plain text, 2,000 characters in all.', 'zorderz' ) );
			} elseif ( 'nav_voice' === $key ) {
				ZDZ_Identity_Pack::plan_key( $plan, $path, 'zdh_settings', 'nav_voice', empty( $v ) || in_array( strtolower( (string) ( is_scalar( $v ) ? $v : '' ) ), array( 'false', 'no', 'off' ), true ) ? 0 : 1 );
			} elseif ( isset( self::TIMES[ $key ] ) ) {
				$times[ self::TIMES[ $key ] ] = $v;
			}
		}
		self::plan_settings( $plan, $numbers, __( 'A number inside the range of its settings box (Zorderz → Doorhangers).', 'zorderz' ) );
		if ( $times ) {
			$clean = ZDH_Walk_Rules::clean( $times, $refused );
			$back  = array_flip( self::TIMES );
			foreach ( $refused as $r ) {
				list( $first, $rest ) = array_pad( explode( '.', $r['path'], 2 ), 2, '' );
				self::refuse( $plan, 'canvassing.' . ( $back[ $first ] ?? $first ) . ( '' !== $rest ? '.' . $rest : '' ), $r['why'] );
			}
			foreach ( $clean as $k => $value ) {
				ZDZ_Identity_Pack::plan_key( $plan, 'canvassing.' . $back[ $k ], ZDH_Walk_Rules::OPTION, $k, $value );
			}
		}
		return $plan;
	}

	/** catalog.yml: what the hanger offers. */
	public static function plan_offer( array $data ) {
		$plan = ZDZ_Identity_Pack::plan();
		if ( isset( $data['canvassing.service'] ) ) {
			self::plan_settings( $plan, array( 'service' => array( 'canvassing.service', $data['canvassing.service'] ) ), __( 'The service in a few words of plain text.', 'zorderz' ) );
		}
		if ( isset( $data['canvassing.hanger_types'] ) ) {
			$types = array_values( array_filter( array_map( function ( $t ) { return is_scalar( $t ) ? sanitize_text_field( (string) $t ) : ''; }, (array) $data['canvassing.hanger_types'] ), 'strlen' ) );
			if ( $types ) {
				ZDZ_Identity_Pack::plan_key( $plan, 'canvassing.hanger_types', 'zdh_settings', 'hanger_types', implode( "\n", $types ) );
			} else {
				self::refuse( $plan, 'canvassing.hanger_types', __( 'Name at least one kind of door hanger.', 'zorderz' ) );
			}
		}
		return $plan;
	}
}
