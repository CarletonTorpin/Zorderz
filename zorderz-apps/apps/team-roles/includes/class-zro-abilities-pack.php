<?php
/**
 * ZRO_Abilities_Pack — the business's own abilities in an Identity Pack: org.yml `team_roles.abilities`.
 *
 *   team_roles:
 *     abilities:
 *       - key: heavy-lifting        # optional: chosen here once and never changed (a-z, 0-9, _ or -); marks and other
 *                                   # files name the ability by it. Without one it is made from the name
 *         label: Heavy lifting      # what people read
 *         group: site               # work (a kind of work) | site (a site condition) | task
 *         type: installs            # only for a kind of work: the kind of project it belongs to, by its key in Jobs
 *         job_role: installer       # only for a task: the Jobs step it stands for
 *
 * Items are not listed here: they come from the catalog. An ability is matched by its key, else by its name, and only
 * the values the pack names are changed. One that was retired is brought back. An entry that fails a check is refused
 * whole. People's marks are in parties.yml (`people[].team_roles.abilities`, ZRO_Pack), applied after this.
 *
 * Revert puts each ability the pack changed back as it was, and takes out the ones it added, unless someone changed that
 * ability or marked a person for it since; History keeps every step.
 *
 * Registered on the Identity Pack's consumer registry (`zdz_identity_pack_consumers`).
 *
 * @package Zorderz\TeamRoles
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRO_Abilities_Pack {

	/** What the most recent apply wrote: ability key => row. Revert compares with it. */
	const APPLIED_OPTION = 'zro_abilities_pack_applied';

	const ENTRY_KEYS = array( 'key', 'label', 'group', 'type', 'job_role' );

	/** The registry entry. */
	public static function consumer() {
		return array(
			'label'    => __( 'Abilities', 'zorderz' ),
			'files'    => array( 'org' ),
			'paths'    => array( 'org' => array( 'team_roles.abilities' ) ),
			'preview'  => array( __CLASS__, 'preview' ),
			'apply'    => array( __CLASS__, 'apply' ),
			'snapshot' => array( __CLASS__, 'snapshot' ),
			'restore'  => array( __CLASS__, 'restore' ),
		);
	}

	/**
	 * What the pack's org file says about abilities, checked: { abilities: [ id => { in, new, key, before, path } ],
	 * refused: [ {path, why} ], unconsumed: [ path ] }. Null when it says nothing about them.
	 */
	public static function plan( array $files ) {
		$rows = $files['org']['team_roles'] ?? null;
		$rows = is_array( $rows ) ? ( $rows['abilities'] ?? null ) : null;
		if ( null === $rows || '' === $rows || array() === $rows ) {
			return null;
		}
		$out = array( 'abilities' => array(), 'refused' => array(), 'unconsumed' => array() );
		$no  = function ( $path, $why ) use ( &$out ) { $out['refused'][] = array( 'path' => $path, 'why' => $why ); };
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) ) {
			$no( 'team_roles.abilities', __( 'Write the abilities as a list, one entry each.', 'zorderz' ) );
			return $out;
		}
		$now   = ZRO_Abilities::all( true );
		$names = array();
		foreach ( $now as $k => $a ) {
			$l = strtolower( $a['label'] );
			if ( ! isset( $names[ $l ] ) || empty( $a['retired'] ) ) {
				$names[ $l ] = (string) $k; // of two with one name, the one in use
			}
		}
		$free = ZRO_Abilities::MAX_COUNT - count( array_filter( $now, function ( $a ) { return 'item' !== $a['group'] && empty( $a['retired'] ); } ) );
		foreach ( $rows as $i => $e ) {
			$label = is_array( $e ) && is_scalar( $e['label'] ?? null ) ? ZRO_Abilities::clean_label( (string) $e['label'] ) : '';
			$key   = is_array( $e ) && is_scalar( $e['key'] ?? null ) ? trim( (string) $e['key'] ) : '';
			$path  = 'team_roles.abilities.' . ( '' !== $key ? $key : ( '' !== $label ? $label : ( $i + 1 ) ) );
			if ( ! is_array( $e ) ) {
				$no( $path, __( 'An ability is a set of named values.', 'zorderz' ) );
				continue;
			}
			foreach ( array_diff( array_map( 'strval', array_keys( $e ) ), self::ENTRY_KEYS ) as $k ) {
				$out['unconsumed'][] = "$path.$k";
			}
			if ( '' !== $key && ! ZRO_Abilities::key_ok( $key ) ) {
				$no( $path, __( 'A key is lower-case letters, digits, _ or -, starts with a letter and has at most 40 characters.', 'zorderz' ) );
				continue;
			}
			$by_name = '' !== $label ? ( $names[ strtolower( $label ) ] ?? '' ) : '';
			$have    = '' !== $key ? ( isset( $now[ $key ] ) ? $key : '' ) : $by_name;
			$before  = '' !== $have ? ( $now[ $have ] ?? null ) : null;
			if ( '' === $label && ! $before ) {
				$no( $path, __( 'Give the ability a name.', 'zorderz' ) );
				continue;
			}
			if ( $before && 'item' === $before['group'] ) {
				$no( $path, __( 'That is an item. Items come from the catalog.', 'zorderz' ) );
				continue;
			}
			if ( $before && ZRO_Abilities::merged_into( $before ) ) {
				$no( $path, __( 'That kind of work moved into items; mark the items instead.', 'zorderz' ) );
				continue;
			}
			if ( '' !== $by_name && $by_name !== $have ) {
				/* translators: %s: key of an ability */
				$no( $path, sprintf( __( 'Another ability here already has that name (its key is %s).', 'zorderz' ), 0 === strpos( $by_name, 'name:' ) ? '-' : $by_name ) );
				continue;
			}
			$in  = '' !== $label ? array( 'label' => $label ) : array();
			$why = self::read_values( $e, $in, $before );
			if ( '' !== $why ) {
				$no( $path, $why );
				continue;
			}
			$id = '' !== $have ? $have : ( '' !== $key ? $key : 'name:' . strtolower( $label ) ); // a new one with no key yet
			if ( isset( $out['abilities'][ $id ] ) ) {
				$no( $path, __( 'This ability is in the file twice.', 'zorderz' ) );
				continue;
			}
			if ( ( ! $before || $before['retired'] ) && --$free < 0 ) {
				$no( $path, __( 'That is as many abilities as the grid can hold. Retire one you no longer use.', 'zorderz' ) );
				continue;
			}
			if ( '' !== $label ) {
				$names[ strtolower( $label ) ] = $id;
			}
			$out['abilities'][ $id ] = array( 'in' => $in, 'new' => ! $before, 'key' => '' !== $have ? $have : $key, 'before' => $before, 'path' => $path );
		}
		return $out;
	}

	/** Read one entry's group, kind of project and Jobs step into $in. '' or why the entry is refused. */
	private static function read_values( array $e, array &$in, $before ) {
		$word  = function ( $k ) use ( $e ) { return is_scalar( $e[ $k ] ?? null ) && ! is_bool( $e[ $k ] ) ? trim( (string) $e[ $k ] ) : ( empty( $e[ $k ] ) ? '' : '?' ); };
		$group = strtolower( $word( 'group' ) );
		if ( 'item' === $group ) {
			return __( 'Items come from the catalog. Here an ability is work, site, or task.', 'zorderz' );
		}
		if ( '' === $group && ! $before ) {
			return __( 'Say its group: work, site, or task.', 'zorderz' );
		}
		if ( '' !== $group && ! isset( ZRO_Abilities::groups()[ $group ] ) ) {
			return __( 'A group is work, site, or task.', 'zorderz' );
		}
		if ( '' !== $group ) {
			$in['group'] = $group;
		}
		$group = $in['group'] ?? $before['group'];
		$type  = $word( 'type' );
		if ( '' !== $type ) {
			$types = ZRO_Abilities::project_types();
			if ( 'work' !== $group ) {
				return __( 'Only a kind of work names a kind of project.', 'zorderz' );
			}
			if ( sanitize_key( $type ) !== $type || ( $types && ! isset( $types[ $type ] ) ) ) {
				return __( 'Jobs has no such kind of project.', 'zorderz' );
			}
			$in['type'] = $type;
		}
		$role = $word( 'job_role' );
		if ( '' !== $role ) {
			if ( 'task' !== $group ) {
				return __( 'Only a task stands for a step in Jobs.', 'zorderz' );
			}
			if ( ! in_array( $role, ZRO_Abilities::job_roles(), true ) ) {
				/* translators: %s: list of steps */
				return sprintf( __( 'A step in Jobs is one of: %s.', 'zorderz' ), implode( ', ', ZRO_Abilities::job_roles() ) );
			}
			$in['job_role'] = $role;
		}
		return '';
	}

	/** The row an entry would leave behind. */
	private static function after( array $v ) {
		$base = $v['before'] ? $v['before'] : array( 'key' => '' !== $v['key'] ? $v['key'] : 'new' );
		return ZRO_Abilities::clean_row( array_merge( $base, $v['in'], array( 'retired' => false ) ) );
	}

	/** One ability as it will be once the pack's org file is applied: the pack's own, else the list's. Null: no such ability. */
	public static function get_after( $key, array $files ) {
		$plan = self::plan( $files );
		foreach ( $plan ? $plan['abilities'] : array() as $v ) {
			if ( '' !== $v['key'] && $v['key'] === (string) $key ) {
				return self::after( $v );
			}
		}
		return ZRO_Abilities::get( $key );
	}

	/** An ability as the preview shows it: "Heavy lifting (Site conditions)". */
	private static function show( array $a ) {
		$types = ZRO_Abilities::project_types();
		$bits  = array_filter( array( ZRO_Abilities::groups()[ $a['group'] ], '' !== $a['type'] ? (string) ( $types[ $a['type'] ] ?? $a['type'] ) : '', $a['job_role'] ), 'strlen' );
		return $a['label'] . ' (' . implode( ', ', $bits ) . ')' . ( $a['retired'] ? '; ' . __( 'not in use', 'zorderz' ) : '' );
	}

	public static function preview( array $files ) {
		$plan = self::plan( $files );
		if ( null === $plan ) {
			return array();
		}
		$rows = array();
		foreach ( $plan['abilities'] as $v ) {
			$to = self::after( $v );
			if ( $to !== $v['before'] ) {
				$rows[] = array( 'file' => 'org', 'path' => $v['path'], 'from' => $v['before'] ? self::show( $v['before'] ) : __( '(not on the list)', 'zorderz' ), 'to' => self::show( $to ) );
			}
		}
		foreach ( $plan['refused'] as $r ) {
			$rows[] = array( 'file' => 'org', 'kind' => 'refused', 'path' => $r['path'], 'why' => $r['why'] );
		}
		foreach ( array_unique( $plan['unconsumed'] ) as $p ) {
			$rows[] = array( 'file' => 'org', 'kind' => 'unconsumed', 'path' => $p );
		}
		return $rows;
	}

	/** Before anything is written: each ability the pack changes, as it is now. */
	public static function snapshot( array $files = array(), $slug = '' ) {
		$plan = self::plan( $files );
		if ( null === $plan ) {
			return null;
		}
		$was = array();
		foreach ( $plan['abilities'] as $v ) {
			if ( $v['before'] ) {
				$was[ $v['key'] ] = $v['before'];
			}
		}
		return array( 'abilities' => $was );
	}

	public static function apply( array $files, $slug = '' ) {
		$plan = self::plan( $files );
		if ( null === $plan ) {
			return array();
		}
		$by   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$did  = array();
		$msgs = array();
		foreach ( $plan['abilities'] as $v ) {
			$r = self::write( $v, $by );
			if ( is_wp_error( $r ) ) {
				/* translators: 1: ability, 2: reason */
				$msgs[] = sprintf( __( 'Abilities: %1$s not set. %2$s', 'zorderz' ), $v['path'], $r->get_error_message() );
				continue;
			}
			if ( $r !== $v['before'] ) {
				$did[ $r['key'] ] = $r;
			}
		}
		update_option( self::APPLIED_OPTION, $did, false );
		/* translators: %d: number of changes */
		$msgs[] = sprintf( _n( 'Abilities: %d change.', 'Abilities: %d changes.', count( $did ), 'zorderz' ), count( $did ) );
		foreach ( $plan['refused'] as $r ) {
			/* translators: 1: path, 2: reason */
			$msgs[] = sprintf( __( 'Abilities: %1$s refused. %2$s', 'zorderz' ), $r['path'], $r['why'] );
		}
		return $msgs;
	}

	/** One entry, written through the page's own checks. */
	private static function write( array $v, $by ) {
		$in = $v['in'];
		if ( $v['new'] ) {
			return ZRO_Abilities::add( $in['label'], $in['group'], $in['type'] ?? '', $by, array( 'key' => $v['key'], 'job_role' => $in['job_role'] ?? '' ) );
		}
		if ( $v['before']['retired'] ) {
			$r = ZRO_Abilities::retire( $v['key'], false, $by );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		return ZRO_Abilities::edit( $v['key'], $in['label'] ?? null, $in['group'] ?? null, $in['type'] ?? null, $by, array( 'job_role' => $in['job_role'] ?? null ) );
	}

	/** Each ability the pack changed goes back, and what it added comes out, unless it was changed or used since. */
	public static function restore( $kept ) {
		$did = get_option( self::APPLIED_OPTION, null );
		delete_option( self::APPLIED_OPTION );
		if ( ! is_array( $kept ) || ! is_array( $did ) ) {
			return array();
		}
		$by    = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$was   = is_array( $kept['abilities'] ?? null ) ? $kept['abilities'] : array();
		$back  = 0;
		$gone  = array();
		$moved = array();
		foreach ( $did as $key => $wrote ) {
			$key = (string) $key;
			$now = ZRO_Abilities::get( $key );
			if ( ! $now || array_diff_key( $now, array( 'order' => 1 ) ) !== array_diff_key( (array) $wrote, array( 'order' => 1 ) ) ) {
				$moved[] = $now ? $now['label'] : $key;
				continue;
			}
			if ( ! isset( $was[ $key ] ) ) {
				if ( ZRO_DB::count_for( array( $key ) ) > ZRO_Pack::own_marks( $key ) ) {
					$moved[] = $now['label']; // someone was marked for it by hand: it is in use
				} else {
					$gone[] = $key;
				}
				continue;
			}
			$b = $was[ $key ];
			$r = ZRO_Abilities::edit( $key, $b['label'], $b['group'], $b['type'], $by, array( 'job_role' => $b['job_role'] ) );
			if ( ! is_wp_error( $r ) && $b['retired'] ) {
				$r = ZRO_Abilities::retire( $key, true, $by );
			}
			if ( is_wp_error( $r ) ) {
				$moved[] = $now['label'];
			} else {
				$back++;
			}
		}
		$back += ZRO_Abilities::drop( $gone, $by, 'taken out again (Identity Pack revert)' );
		/* translators: %d: number of changes */
		$msgs = array( sprintf( _n( '%d change put back.', '%d changes put back.', $back, 'zorderz' ), $back ) );
		if ( $moved ) {
			/* translators: %s: list of abilities */
			$msgs[] = sprintf( __( 'changed or used since the pack, so left as they are: %s.', 'zorderz' ), implode( ', ', array_unique( $moved ) ) );
		}
		return $msgs;
	}
}
