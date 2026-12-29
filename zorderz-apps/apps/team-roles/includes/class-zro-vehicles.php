<?php
/**
 * ZRO_Vehicles — the business's vehicles and trailers, who each is assigned to, and who may take which.
 *
 * THE LIST has its own option (zro_vehicles), apart from the abilities. Core ships none: an administrator adds them on
 * the page, or an Identity Pack writes them (org.yml `team_roles.vehicles`, ZRO_Vehicles_Pack). Each entry:
 *   key          never changes once made: marks, the history and other apps refer to it
 *   kind         truck, van, car or trailer; a site may add its own on the `zro_vehicle_kinds` filter
 *   name, brand  what people call it, and the name painted on it ('' for none)
 *   length_ft    a trailer's length with its tongue, always in feet (0 = not known); shown in the business's units
 *   assigned_to  one team member, or 0 for nobody
 *   on           off the list: nobody may take it
 * An entry is turned off, never deleted: the history and other apps' records name it.
 *
 * A PERSON'S MARK for a vehicle is a row in the answers table under "vehicle:<key>" (Can or Can't), kept and logged like
 * any other mark. No row means: the general ability decides.
 *
 * THE GENERAL ABILITY is one of the business's own abilities, the one that says someone may drive its vehicles. The
 * business chooses it on the page (option zro_vehicle_ability). Until it does, a vehicle nobody is marked for belongs to
 * the admin tier and to the person it is assigned to.
 *
 * THE RULE (may_take), in order:
 *   an unknown vehicle, someone not on the team, the shared device ... no
 *   the vehicle is off the list ...................................... no, for everyone
 *   the admin tier (owners and administrators) ....................... yes, any
 *   assigned to someone: to this person .............................. yes
 *                        to anyone else .............................. no (theirs alone, and the admin tier's)
 *   this person's mark for it: Can't ................................. no
 *                              Can ................................... yes
 *   no mark: the general ability is Can .............................. yes
 *            anything else, Learning too, or no ability chosen ....... no
 *
 * WHAT OTHER APPS ASK
 *   apply_filters( 'zdz_person_can', null, $user_id, 'vehicle:<key>' )        the usual can / level / why
 *   apply_filters( 'zdz_person_can', null, $user_id, 'drive_company_vehicle' )  the general ability, whatever it is called
 *   apply_filters( 'zdz_company_vehicles', null, array( 'kind' => 'trailer', 'for' => $user_id, 'off' => false ) )
 *       -> rows of { key, kind, kind_label, name, brand, length_ft, on, assigned ('' | someone | yours) } and, with
 *          'for', { may, why }. An empty list: the business has none. Nobody is named: who has a vehicle is on Team
 *          Roles' own page, for the admin tier.
 *
 * @package Zorderz\TeamRoles
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRO_Vehicles {

	const OPTION         = 'zro_vehicles';
	const GENERAL_OPTION = 'zro_vehicle_ability';
	const PREFIX         = 'vehicle:';

	/** The key other apps ask the general ability by, whichever one the business chose. */
	const GENERAL = 'drive_company_vehicle';

	/** What the page sends to have the ability added for it (never an ability's key: those are letters, digits and _). */
	const GENERAL_ADD = '+';

	const MAX_COUNT     = 60;
	const MAX_NAME      = 40;
	const MAX_KEY       = 40;
	const MAX_LENGTH_FT = 80;
	const FT_TO_M       = 0.3048;

	private static $memo    = null;
	private static $general = array(); // user id => the general ability's answer
	private static $marks   = array(); // user id => vehicle key => level, read for a whole page at once (prime())

	public static function init() {
		add_filter( 'zdz_company_vehicles', array( __CLASS__, 'filter_list' ), 10, 2 );
	}

	public static function flush() {
		self::$memo = null;
		self::forget_answers();
	}

	/** A mark changed: what was read of people's marks is out of date (ZRO_DB calls this after every write). */
	public static function forget_answers() {
		self::$general = array();
		self::$marks   = array();
	}

	/* ── the list ─────────────────────────────────────────────────────────────────────────────── */

	/** The kinds of vehicle: slug => label, in display order. */
	public static function kinds() {
		$out  = array(
			'truck'   => __( 'Truck', 'zorderz' ),
			'van'     => __( 'Van', 'zorderz' ),
			'car'     => __( 'Car', 'zorderz' ),
			'trailer' => __( 'Trailer', 'zorderz' ),
		);
		$more = apply_filters( 'zro_vehicle_kinds', array() );
		foreach ( is_array( $more ) ? $more : array() as $slug => $label ) {
			$label = is_scalar( $label ) ? ZRO_DB::plain( (string) $label, 24 ) : '';
			if ( is_string( $slug ) && self::kind_ok( $slug ) && '' !== $label && ! isset( $out[ $slug ] ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	private static function kind_ok( $slug ) {
		return is_string( $slug ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,15}\z/', $slug );
	}

	/** A kind's label; one a site no longer adds reads as its own word. */
	public static function kind_label( $slug ) {
		$k = self::kinds();
		return $k[ $slug ] ?? ucfirst( str_replace( '_', ' ', (string) $slug ) );
	}

	/** May this be a vehicle's key? */
	public static function key_ok( $key ) {
		return is_string( $key ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,' . ( self::MAX_KEY - 1 ) . '}\z/', $key );
	}

	/** One entry made safe; null when it has no usable key or name. */
	public static function clean_row( array $r ) {
		$key  = is_scalar( $r['key'] ?? null ) ? (string) $r['key'] : '';
		$name = ZRO_DB::plain( is_scalar( $r['name'] ?? null ) ? (string) $r['name'] : '', self::MAX_NAME );
		if ( ! self::key_ok( $key ) || '' === $name ) {
			return null;
		}
		$kind = self::kind_ok( $r['kind'] ?? '' ) ? (string) $r['kind'] : 'truck';
		return array(
			'key'         => $key,
			'kind'        => $kind,
			'name'        => $name,
			'brand'       => ZRO_DB::plain( is_scalar( $r['brand'] ?? null ) ? (string) $r['brand'] : '', self::MAX_NAME ),
			'length_ft'   => self::length_of( $kind, $r['length_ft'] ?? 0 ),
			'assigned_to' => max( 0, (int) ( is_scalar( $r['assigned_to'] ?? null ) ? $r['assigned_to'] : 0 ) ),
			'on'          => ! array_key_exists( 'on', $r ) || ! empty( $r['on'] ),
			'order'       => (int) ( $r['order'] ?? 0 ),
			'added_by'    => (int) ( $r['added_by'] ?? 0 ),
			'added_at'    => (string) ( $r['added_at'] ?? '' ),
		);
	}

	/** A length in feet, one decimal, 0 to MAX_LENGTH_FT. Only a trailer has one. */
	public static function length_of( $kind, $ft ) {
		return 'trailer' === $kind && is_numeric( $ft ) ? round( max( 0.0, min( (float) self::MAX_LENGTH_FT, (float) $ft ) ), 1 ) : 0.0;
	}

	/** Every entry in display order (off ones too, unless $on_only): key => entry. */
	public static function all( $on_only = false ) {
		if ( null === self::$memo ) {
			self::$memo = self::sorted( get_option( self::OPTION, array() ) );
		}
		return $on_only ? array_filter( self::$memo, function ( $v ) { return $v['on']; } ) : self::$memo;
	}

	/** A stored list, cleaned, one entry per key, by kind and then in the order they were added. */
	private static function sorted( $raw ) {
		$list = array();
		foreach ( is_array( $raw ) ? $raw : array() as $r ) {
			$c = is_array( $r ) ? self::clean_row( $r ) : null;
			if ( $c && ! isset( $list[ $c['key'] ] ) ) {
				$list[ $c['key'] ] = $c;
			}
		}
		$at = array_flip( array_keys( self::kinds() ) );
		uasort( $list, function ( $a, $b ) use ( $at ) {
			return array( $at[ $a['kind'] ] ?? 99, $a['order'], $a['name'] ) <=> array( $at[ $b['kind'] ] ?? 99, $b['order'], $b['name'] );
		} );
		return $list;
	}

	public static function get( $key ) {
		$all = self::all();
		return is_scalar( $key ) ? ( $all[ (string) $key ] ?? null ) : null;
	}

	/** "vehicle:big_trailer" -> "big_trailer"; anything else -> null. */
	public static function key_of( $cell ) {
		$cell = is_scalar( $cell ) ? (string) $cell : '';
		return 0 === strpos( $cell, self::PREFIX ) && strlen( $cell ) > strlen( self::PREFIX ) ? substr( $cell, strlen( self::PREFIX ) ) : null;
	}

	/** The key a person's mark for this vehicle is kept under. */
	public static function cell( $key ) {
		return self::PREFIX . $key;
	}

	/** Write one entry into the stored list as it is at this moment (someone else may have saved since this request read it). */
	private static function put( array $row ) {
		$list                = self::sorted( ZRO_DB::fresh_option( self::OPTION ) );
		$list[ $row['key'] ] = $row;
		update_option( self::OPTION, array_values( $list ), false );
		self::flush();
	}

	/* ── changing the list (the caller has decided the actor may) ─────────────────────────────── */

	private static function err( $code, $msg, $status = 400 ) {
		return new WP_Error( $code, $msg, array( 'status' => $status ) );
	}

	/** A new key from the kind and the name: lower-case words joined by _, unique in the list. */
	private static function key_for( $kind, $name ) {
		$base = strtolower( function_exists( 'remove_accents' ) ? remove_accents( (string) $name ) : (string) $name );
		$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', str_replace( '&', ' and ', $base ) ), '_' );
		$base = ( 0 === strpos( $base, $kind ) ? '' : $kind . '_' ) . $base;
		$base = rtrim( substr( $base, 0, self::MAX_KEY - 3 ), '_' );
		$all  = self::all();
		$key  = $base;
		$n    = 2;
		while ( isset( $all[ $key ] ) ) {
			$key = $base . '_' . $n++;
		}
		return $key;
	}

	/** The fields someone may send (kind, name, brand, length_ft, assigned_to, on), checked over the entry as it was. */
	private static function fields( array $in, $old = null ) {
		$f    = $old ? $old : array( 'kind' => 'truck', 'name' => '', 'brand' => '', 'length_ft' => 0.0, 'assigned_to' => 0, 'on' => true );
		$text = function ( $k ) use ( $in ) { return is_scalar( $in[ $k ] ) ? (string) $in[ $k ] : ''; };
		if ( array_key_exists( 'kind', $in ) ) {
			$kinds = self::kinds();
			if ( ! isset( $kinds[ $text( 'kind' ) ] ) && ! ( $old && $text( 'kind' ) === $old['kind'] ) ) {
				/* translators: %s: list of kinds of vehicle */
				return self::err( 'bad_kind', sprintf( __( 'Choose a kind of vehicle: %s.', 'zorderz' ), strtolower( implode( ', ', $kinds ) ) ) );
			}
			$f['kind'] = $text( 'kind' );
		}
		if ( array_key_exists( 'name', $in ) ) {
			$f['name'] = ZRO_DB::plain( $text( 'name' ), self::MAX_NAME );
		}
		if ( '' === $f['name'] ) {
			return self::err( 'no_name', __( 'Give it a name.', 'zorderz' ) );
		}
		if ( array_key_exists( 'brand', $in ) ) {
			$f['brand'] = ZRO_DB::plain( $text( 'brand' ), self::MAX_NAME );
		}
		if ( array_key_exists( 'length_ft', $in ) ) {
			$l = trim( $text( 'length_ft' ) );
			if ( '' !== $l && ( ! is_numeric( $l ) || (float) $l < 0 || (float) $l > self::MAX_LENGTH_FT ) ) {
				/* translators: 1: the longest length allowed, with its unit */
				return self::err( 'bad_length', sprintf( __( 'A trailer\'s length is 0 to %1$s. Leave it empty when it is not known.', 'zorderz' ), self::length_words( self::MAX_LENGTH_FT ) ) );
			}
			$f['length_ft'] = '' === $l ? 0.0 : (float) $l;
		}
		if ( array_key_exists( 'assigned_to', $in ) ) {
			$who = is_numeric( $in['assigned_to'] ) ? (int) $in['assigned_to'] : 0;
			// Checked only when it changes: someone who has since left the team stays assigned through a change of the
			// name or the length, until an administrator chooses someone else or nobody.
			if ( $who > 0 && ( ! $old || $who !== (int) $old['assigned_to'] ) && ! zro_is_team_member( $who ) ) {
				return self::err( 'no_person', __( 'Assign it to someone on the team, or to nobody.', 'zorderz' ) );
			}
			$f['assigned_to'] = max( 0, $who );
		}
		if ( array_key_exists( 'on', $in ) ) {
			$f['on'] = in_array( strtolower( trim( is_bool( $in['on'] ) ? ( $in['on'] ? '1' : '' ) : $text( 'on' ) ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return $f;
	}

	/** The entry another one already has this name, or null. */
	private static function name_taken( $name, $except = '' ) {
		foreach ( self::all() as $k => $v ) {
			if ( $k !== $except && 0 === strcasecmp( $v['name'], $name ) ) {
				return $v;
			}
		}
		return null;
	}

	private static function taken( $name ) {
		/* translators: %s: name of a vehicle */
		return self::err( 'exists', sprintf( __( 'There is already a vehicle called "%s".', 'zorderz' ), $name ), 409 );
	}

	/** Add one. $key: a key chosen beforehand (an Identity Pack's), else one is made from its name. The entry, or WP_Error. */
	public static function add( array $in, $by, $key = '', $source = 'ability' ) {
		$f = self::fields( $in );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		if ( self::name_taken( $f['name'] ) ) {
			return self::taken( $f['name'] );
		}
		$all = self::all();
		if ( '' !== $key && ( ! self::key_ok( $key ) || isset( $all[ $key ] ) ) ) {
			return self::err( 'bad_key', __( 'That key can\'t be used for a new vehicle.', 'zorderz' ) );
		}
		if ( count( $all ) >= self::MAX_COUNT ) {
			return self::err( 'too_many', __( 'That is as many as the list holds. Change one you no longer use.', 'zorderz' ) );
		}
		$max = 0;
		foreach ( $all as $v ) {
			$max = max( $max, (int) $v['order'] );
		}
		$row = self::clean_row( array_merge( $f, array(
			'key'      => '' !== $key ? $key : self::key_for( $f['kind'], $f['name'] ),
			'order'    => $max + 10,
			'added_by' => (int) $by,
			'added_at' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
		) ) );
		self::put( $row );
		self::log( $row['key'], $by, 'Added ' . self::describe( $row ) . ( $row['assigned_to'] ? ', assigned to ' . self::person( $row['assigned_to'] ) : '' ) . ( $row['on'] ? '' : ', off the list' ), $source );
		return $row;
	}

	/** Change one. Its key stays, so every mark and record keeps its meaning. The entry, or WP_Error. */
	public static function edit( $key, array $in, $by, $source = 'ability' ) {
		$old = self::get( $key );
		if ( ! $old ) {
			return self::err( 'no_vehicle', __( 'That vehicle is not on the list. Reload Team Roles.', 'zorderz' ), 404 );
		}
		$f = self::fields( $in, $old );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		if ( self::name_taken( $f['name'], $old['key'] ) ) {
			return self::taken( $f['name'] );
		}
		$row = self::clean_row( array_merge( $old, $f ) );
		if ( $row === $old ) {
			return $row;
		}
		self::put( $row );
		$what = array();
		if ( $row['name'] !== $old['name'] ) {
			$what[] = 'renamed from "' . $old['name'] . '"';
		}
		if ( $row['kind'] !== $old['kind'] || $row['brand'] !== $old['brand'] || $row['length_ft'] !== $old['length_ft'] ) {
			$what[] = self::describe( $row );
		}
		if ( $row['assigned_to'] !== $old['assigned_to'] ) {
			$what[] = $row['assigned_to'] ? 'assigned to ' . self::person( $row['assigned_to'] ) : 'no longer assigned';
		}
		if ( $row['on'] !== $old['on'] ) {
			$what[] = $row['on'] ? 'back on the list' : 'off the list';
		}
		self::log( $row['key'], $by, $row['name'] . ': ' . implode( '; ', $what ), $source );
		return $row;
	}

	/** Take entries out of the list again: only for undoing what an Identity Pack added (ZRO_Vehicles_Pack). */
	public static function drop( array $keys, $by, $detail ) {
		$list = self::sorted( ZRO_DB::fresh_option( self::OPTION ) );
		$gone = array_intersect_key( $list, array_flip( array_map( 'strval', $keys ) ) );
		if ( ! $gone ) {
			return 0;
		}
		update_option( self::OPTION, array_values( array_diff_key( $list, $gone ) ), false );
		self::flush();
		foreach ( $gone as $k => $v ) {
			self::log( $k, $by, $v['name'] . ': ' . $detail, 'pack' );
		}
		return count( $gone );
	}

	/** A length in feet, in the business's units: "20 ft", or "6.1 m" for a metric business. '' when not known. */
	public static function length_words( $ft ) {
		$ft = (float) $ft;
		if ( $ft <= 0 ) {
			return '';
		}
		$bp     = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'metric' ) && method_exists( 'ZDZ_Business_Profile', 'number' );
		$metric = $bp && ZDZ_Business_Profile::metric();
		$v      = round( $metric ? $ft * self::FT_TO_M : $ft, 1 );
		$places = floor( $v ) === $v ? 0 : 1;
		return ( $bp ? ZDZ_Business_Profile::number( $v, $places ) : number_format( $v, $places ) ) . ( $metric ? ' m' : ' ft' );
	}

	private static function describe( array $v ) {
		$bits = array( self::kind_label( $v['kind'] ) );
		if ( '' !== $v['brand'] ) {
			$bits[] = $v['brand'];
		}
		if ( $v['length_ft'] > 0 ) {
			$bits[] = self::length_words( $v['length_ft'] );
		}
		return $v['name'] . ' (' . implode( ', ', $bits ) . ')';
	}

	private static function person( $uid ) {
		$u = get_userdata( (int) $uid );
		return $u ? (string) $u->display_name : 'someone';
	}

	private static function log( $key, $by, $detail, $source = 'ability' ) {
		ZRO_DB::log( array( 'user_id' => 0, 'ability' => '' === $key ? '' : self::cell( $key ), 'changed_by' => (int) $by, 'source' => $source, 'detail' => 'Vehicles: ' . $detail ) );
	}

	/* ── the general ability ──────────────────────────────────────────────────────────────────── */

	/** Can this ability decide who drives: one of the business's own, in use (an item is sold and installed, not driven)? */
	private static function may_decide( $key ) {
		$a = is_string( $key ) && '' !== $key ? ZRO_Abilities::get( $key ) : null;
		return $a && 'item' !== $a['group'] && empty( $a['retired'] );
	}

	/**
	 * The ability that decides for a vehicle with no mark: its key, or '' when there is none. The business's choice;
	 * where it never made one, an ability already kept under the key other apps ask by (GENERAL).
	 */
	public static function general_key() {
		$k = get_option( self::GENERAL_OPTION, null );
		$k = is_string( $k ) ? $k : self::GENERAL;
		return self::may_decide( $k ) ? $k : '';
	}

	/** The name of that ability, or ''. */
	public static function general_label() {
		$k = self::general_key();
		$a = '' !== $k ? ZRO_Abilities::get( $k ) : null;
		return $a ? (string) $a['label'] : '';
	}

	/** The name an administrator's "add one for me" gives the ability. */
	public static function general_new_label() {
		return __( 'Drive a company vehicle', 'zorderz' );
	}

	/**
	 * Choose the ability that decides: a key, '' for none, or GENERAL_ADD to add one (general_new_label()) and choose it.
	 * The key chosen, or WP_Error.
	 */
	public static function set_general( $key, $by, $source = 'ability' ) {
		$key = is_scalar( $key ) ? trim( (string) $key ) : '';
		if ( self::GENERAL_ADD === $key ) {
			$label = self::general_new_label();
			foreach ( ZRO_Abilities::all() as $a ) {
				if ( 'item' !== $a['group'] && 0 === strcasecmp( $a['label'], $label ) ) {
					$key = $a['key']; // it is there already
				}
			}
			if ( self::GENERAL_ADD === $key ) {
				$a = ZRO_Abilities::add( $label, 'task', '', (int) $by );
				if ( is_wp_error( $a ) ) {
					return $a;
				}
				$key = $a['key'];
			}
		}
		if ( '' !== $key && ! self::may_decide( $key ) ) {
			return self::err( 'no_ability', __( 'Choose one of your abilities that is in use.', 'zorderz' ), 404 );
		}
		$was = self::general_key();
		update_option( self::GENERAL_OPTION, $key, false );
		self::flush();
		if ( $was !== $key ) {
			self::log( '', $by, '' === $key ? 'no ability decides who may take a vehicle with no mark' : '"' . self::general_label() . '" decides who may take a vehicle with no mark', $source );
		}
		return $key;
	}

	/** One person's answer for the general ability ({can, level, why}), or null when none is chosen. */
	private static function general_answer( $uid ) {
		$key = self::general_key();
		if ( '' === $key ) {
			return null;
		}
		if ( ! isset( self::$general[ $uid ] ) ) {
			self::$general[ $uid ] = ZRO_Roles::person_can( $uid, $key );
		}
		return self::$general[ $uid ];
	}

	/** The general ability asked by the name other apps use (GENERAL), in the three-key shape. */
	public static function general_can( $uid ) {
		$uid = is_numeric( $uid ) ? (int) $uid : 0;
		$a   = $uid > 0 ? self::general_answer( $uid ) : null;
		if ( null !== $a ) {
			return $a;
		}
		return self::no( $uid > 0 ? __( 'No ability is chosen for driving the company\'s vehicles.', 'zorderz' ) : __( 'No person was named.', 'zorderz' ) );
	}

	/* ── the answer ───────────────────────────────────────────────────────────────────────────── */

	private static function no( $why, $level = 'cannot' ) {
		return array( 'can' => false, 'level' => $level, 'why' => $why );
	}

	private static function yes( $why ) {
		return array( 'can' => true, 'level' => 'can', 'why' => $why );
	}

	/**
	 * May this person take this vehicle? The rule in the header, in the three-key shape of zdz_person_can. $viewer: who
	 * reads the reason, the person asked about ("assigned to you", also when it is not said) or someone else ("to them").
	 */
	public static function may_take( $uid, $key, $viewer = null ) {
		$uid = is_numeric( $uid ) ? (int) $uid : 0;
		$v   = self::get( $key );
		if ( ! $v ) {
			/* translators: %s: key of a vehicle */
			return self::no( sprintf( __( 'Team Roles has no vehicle "%s".', 'zorderz' ), is_scalar( $key ) ? (string) $key : '' ) );
		}
		if ( ! zro_is_team_member( $uid ) ) { // the shared device and nobody signed in are not on the team
			return self::no( __( 'Only someone on the team may take a company vehicle.', 'zorderz' ) );
		}
		if ( ! $v['on'] ) {
			/* translators: %s: name of a vehicle */
			return self::no( sprintf( __( '%s is off the list.', 'zorderz' ), $v['name'] ) );
		}
		if ( zro_user_is_admin( $uid ) ) {
			return self::yes( __( 'Owners and administrators may take any vehicle.', 'zorderz' ) );
		}
		if ( $v['assigned_to'] > 0 ) {
			if ( $v['assigned_to'] !== $uid ) {
				/* translators: %s: name of a vehicle */
				return self::no( sprintf( __( '%s is assigned to someone else.', 'zorderz' ), $v['name'] ) );
			}
			return self::yes( sprintf(
				null === $viewer || (int) $viewer === $uid
					/* translators: %s: name of a vehicle */
					? __( '%s is assigned to you.', 'zorderz' )
					/* translators: %s: name of a vehicle */
					: __( '%s is assigned to them.', 'zorderz' ),
				$v['name']
			) );
		}
		$level = isset( self::$marks[ $uid ] ) ? ( self::$marks[ $uid ][ $v['key'] ] ?? '' ) : (string) ( ZRO_DB::answer( $uid, self::cell( $v['key'] ) )['level'] ?? '' );
		if ( 'cannot' === $level ) {
			/* translators: %s: name of a vehicle */
			return self::no( sprintf( __( 'Marked Can\'t for %s.', 'zorderz' ), $v['name'] ) );
		}
		if ( 'can' === $level ) {
			/* translators: %s: name of a vehicle */
			return self::yes( sprintf( __( 'Marked Can for %s.', 'zorderz' ), $v['name'] ) );
		}
		$g = self::general_answer( $uid );
		if ( null === $g ) {
			return self::no( __( 'Not marked for this vehicle.', 'zorderz' ) );
		}
		$label = self::general_label();
		if ( ! empty( $g['can'] ) ) {
			/* translators: %s: name of an ability */
			return self::yes( sprintf( __( 'Marked Can for "%s".', 'zorderz' ), $label ) );
		}
		if ( 'learning' === ( $g['level'] ?? '' ) ) {
			/* translators: %s: name of an ability */
			return self::no( sprintf( __( 'Still learning "%s", so not alone yet.', 'zorderz' ), $label ), 'learning' );
		}
		/* translators: %s: name of an ability */
		return self::no( sprintf( __( 'Not marked Can for "%s".', 'zorderz' ), $label ) );
	}

	/** One read for many people's vehicle marks and general ability (for_page), instead of one per person and vehicle. */
	public static function prime( array $uids ) {
		$uids = array_values( array_filter( array_map( 'intval', $uids ) ) );
		if ( ! $uids ) {
			return;
		}
		$all    = ZRO_DB::answers_for( $uids );
		$gen    = self::general_key();
		$merged = '' !== $gen && ZRO_Abilities::merged_into( ZRO_Abilities::get( $gen ) ); // answered from items: asked one by one
		foreach ( $uids as $u ) {
			self::$marks[ $u ] = array();
			foreach ( $all[ $u ] ?? array() as $k => $a ) {
				$vk = self::key_of( $k );
				if ( null !== $vk ) {
					self::$marks[ $u ][ $vk ] = (string) $a['level'];
				}
			}
			if ( '' !== $gen && ! $merged && ! isset( self::$general[ $u ] ) ) {
				$lv                  = (string) ( $all[ $u ][ $gen ]['level'] ?? 'cannot' );
				self::$general[ $u ] = array( 'can' => 'can' === $lv, 'level' => $lv, 'why' => '' );
			}
		}
	}

	/**
	 * zdz_company_vehicles( null, array( 'kind' => '', 'for' => $user_id, 'off' => false ) ): the list, for a caller that
	 * has already decided its viewer may see it. With 'for', each row says whether that person may take it. This app is the
	 * authority: whatever an earlier filter returned is replaced.
	 */
	public static function filter_list( $prior = null, $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		$kind = is_scalar( $args['kind'] ?? '' ) ? (string) ( $args['kind'] ?? '' ) : '';
		$for  = is_numeric( $args['for'] ?? 0 ) ? (int) ( $args['for'] ?? 0 ) : 0;
		$out  = array();
		foreach ( self::all( empty( $args['off'] ) ) as $k => $v ) {
			if ( '' !== $kind && $kind !== $v['kind'] ) {
				continue;
			}
			$row = array(
				'key'        => (string) $k,
				'kind'       => $v['kind'],
				'kind_label' => self::kind_label( $v['kind'] ),
				'name'       => $v['name'],
				'brand'      => $v['brand'],
				'length_ft'  => $v['length_ft'],
				'on'         => $v['on'],
				'assigned'   => self::assigned_word( $v, $for ),
			);
			if ( $for > 0 ) {
				$a          = self::may_take( $for, $k );
				$row['may'] = (bool) $a['can'];
				$row['why'] = (string) $a['why'];
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Who has it, naming nobody: '' (nobody), 'yours' ($viewer has it) or 'someone'. */
	private static function assigned_word( array $v, $viewer ) {
		return $v['assigned_to'] ? ( (int) $viewer === $v['assigned_to'] ? 'yours' : 'someone' ) : '';
	}

	/**
	 * For Team Roles' own page: the list, the kinds, the ability that decides, and for each person the viewer may see,
	 * what they may take. The admin tier gets every entry (off ones too), who each is assigned to and everyone's answers.
	 * Anyone else gets the entries in use, whether one is theirs, and only their own answers: on a crew lead's page a
	 * member's answer ("assigned to you") would say who has which.
	 */
	public static function for_page( $viewer, array $people ) {
		$admin = zro_user_is_admin( $viewer );
		$list  = array();
		foreach ( self::all( ! $admin ) as $k => $v ) {
			$row = array(
				'key'        => (string) $k,
				'cell'       => self::cell( $k ),
				'kind'       => $v['kind'],
				'kind_label' => self::kind_label( $v['kind'] ),
				'name'       => $v['name'],
				'brand'      => $v['brand'],
				'length_ft'  => $v['length_ft'],
				'length'     => self::length_words( $v['length_ft'] ),
				'on'         => $v['on'],
			);
			if ( $admin ) {
				$row['assigned_to']   = $v['assigned_to'];
				$row['assigned_name'] = $v['assigned_to'] ? self::person( $v['assigned_to'] ) : '';
			} else {
				$row['assigned'] = self::assigned_word( $v, $viewer );
			}
			$list[] = $row;
		}
		$pids = array();
		foreach ( $people as $p ) {
			if ( $admin || (int) $p['id'] === (int) $viewer ) {
				$pids[] = (int) $p['id'];
			}
		}
		$may = array();
		if ( $list ) {
			self::prime( $pids );
			foreach ( $pids as $pid ) {
				$may[ $pid ] = self::answers_of( $pid, array_column( $list, 'key' ), $viewer );
			}
			self::forget_answers();
		}
		return array(
			'list'    => $list,
			'kinds'   => self::kinds(),
			'may'     => (object) $may,
			'general' => array( 'key' => $admin ? self::general_key() : '', 'label' => self::general_label(), 'add' => $admin ? self::general_new_label() : '' ),
		);
	}

	/** What one person may take of these vehicles: key => { can, why }. */
	public static function answers_of( $uid, array $keys, $viewer = null ) {
		$out = array();
		foreach ( $keys as $k ) {
			$a                  = self::may_take( $uid, $k, $viewer );
			$out[ (string) $k ] = array( 'can' => (bool) $a['can'], 'why' => (string) $a['why'] );
		}
		return $out;
	}
}
