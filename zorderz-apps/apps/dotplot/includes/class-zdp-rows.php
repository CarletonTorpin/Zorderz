<?php
/**
 * ZDP_Rows: what a row of a plot is.
 *
 * A mark says what puts a dot in a cell; a kind of row says what the rows are and, with it, whose rows a person sees. The
 * two are apart, so that the rule on who may see a job is written once, by the app that keeps the jobs.
 *
 * People ('party') are this class's own. An app adds a kind on the filter zdz_dotplot_rows, in the same file as its marks:
 *   key, label ("A job"), plural ("jobs")
 *   sorts    [ key => label ] orders its own statement can give (the others are worked out from the dots)
 *   groups   [ key => label ] what its rows can be grouped by
 *   bands    [ group key => values in the order they are to stand in ] (else by their label)
 *   rows     callable( array $ctx, array $args ): [ 'total' => n, 'rows' => [ [ key, label, sub, groups ] ] ]
 *              $ctx   ZDP_Access::of(): the rows are cut to it there, in the statement
 *              $args  count_only (just the total), limit (0: all), orderby, order
 *
 * A mark sent as an event can name a kind of row nobody declared ("customer"). Its rows are then the values the events
 * themselves carry, and there is nothing to group by.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_Rows {

	/** @var array<string,array>|null */
	private static $all = null;

	public static function flush(): void {
		self::$all = null;
	}

	/** Every kind of row there is a mark for, people first. */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$out = array();
		foreach ( array_merge( array( self::people() ), (array) apply_filters( 'zdz_dotplot_rows', array() ) ) as $r ) {
			$key = is_array( $r ) ? ZDZ_Report_Spec::slug( $r['key'] ?? '' ) : '';
			if ( '' !== $key && ! isset( $out[ $key ] ) && is_callable( $r['rows'] ?? null ) ) {
				$out[ $key ] = array_merge( array( 'label' => $key, 'plural' => $key, 'sorts' => array(), 'groups' => array(), 'bands' => array() ), $r, array( 'key' => $key ) );
			}
		}
		$used = array();
		foreach ( ZDP_Marks::all() as $m ) {
			foreach ( $m['rows'] as $row ) {
				$used[ $row ] = true;
				if ( ! isset( $out[ $row ] ) ) {
					$name        = ucfirst( str_replace( array( '_', '-', '.' ), ' ', $row ) );
					$out[ $row ] = array( 'key' => $row, 'label' => $name, 'plural' => $name, 'sorts' => array(), 'groups' => array(), 'bands' => array(), 'rows' => null );
				}
			}
		}
		return self::$all = array_intersect_key( $out, $used );
	}

	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/** The orders that are worked out from the dots, so they are known only once the dots are read. */
	public static function dot_sorts(): array {
		return array(
			'first' => __( 'First activity', 'zorderz' ),
			'last'  => __( 'Most recent', 'zorderz' ),
			'total' => __( 'Most active', 'zorderz' ),
			'gap'   => __( 'Longest silence', 'zorderz' ),
		);
	}

	/* ── people ─────────────────────────────────────────────────────────────────────────────────────────────── */

	private static function people(): array {
		return array(
			'key'    => ZDP_Access::PEOPLE,
			'label'  => __( 'A person on the team', 'zorderz' ),
			'plural' => __( 'people', 'zorderz' ),
			'sorts'  => array( 'name' => __( 'Name', 'zorderz' ), 'joined' => __( 'When they joined', 'zorderz' ) ),
			'groups' => array( 'role' => __( 'Role', 'zorderz' ) ),
			'rows'   => array( __CLASS__, 'people_rows' ),
		);
	}

	/**
	 * The team: for an administrator everybody with an account here (somebody who left keeps the row their dots stand on),
	 * a crew lead's own crew, or just the person. The shared device and Privacy View accounts are no people, and neither is
	 * a website account without a place on the team.
	 */
	public static function people_rows( array $ctx, array $args ): array {
		if ( ZDP_Access::NONE === $ctx['tier'] ) {
			return array( 'total' => 0, 'rows' => array() );
		}
		$by  = 'joined' === ( $args['orderby'] ?? '' ) ? 'registered' : 'display_name';
		$q   = array( 'orderby' => $by, 'order' => 'desc' === ( $args['order'] ?? '' ) ? 'DESC' : 'ASC', 'number' => -1 );
		if ( ZDP_Access::ALL !== $ctx['tier'] ) {
			$q['include'] = array_map( 'intval', $ctx['people'] ) ?: array( 0 );
		}
		$rows = array();
		foreach ( (array) get_users( $q ) as $u ) {
			$uid = (int) $u->ID;
			if ( ! self::on_the_team( $u ) && $uid !== (int) $ctx['viewer'] ) {
				continue;
			}
			$rows[] = $u;
		}
		$total = count( $rows );
		if ( ! empty( $args['count_only'] ) ) {
			return array( 'total' => $total, 'rows' => array() );
		}
		if ( ! empty( $args['limit'] ) ) {
			$rows = array_slice( $rows, 0, (int) $args['limit'] );
		}
		$out = array();
		foreach ( $rows as $u ) {
			$uid   = (int) $u->ID;
			$codes = ZDP_Marks::codes_of( $uid );
			$out[] = array(
				'key'    => (string) $uid,
				'label'  => '' !== trim( (string) $u->display_name ) ? (string) $u->display_name : (string) $u->user_login,
				'sub'    => (string) ( $codes[0] ?? '' ),
				'groups' => array( 'role' => self::role_of( $u ) ),
			);
		}
		return array( 'total' => $total, 'rows' => $out );
	}

	private static function on_the_team( $u ): bool {
		$uid = (int) $u->ID;
		if ( ZDP_Access::shared( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return false;
		}
		foreach ( (array) $u->roles as $r ) {
			if ( 'administrator' === $r || 0 === strpos( (string) $r, 'zdz_' ) ) {
				return true;
			}
		}
		return user_can( $uid, 'zdz_access_app' ) || (bool) get_user_meta( $uid, 'zdz_inactive', true );
	}

	/** The role's name, to head a band with. What somebody may see is never decided by it. */
	private static function role_of( $u ): string {
		$slug  = (string) ( array_values( (array) $u->roles )[0] ?? '' );
		$names = function_exists( 'wp_roles' ) ? wp_roles()->role_names : array();
		if ( '' === $slug ) {
			return __( 'No role', 'zorderz' );
		}
		return isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : ucfirst( str_replace( array( 'zdz_', '_' ), array( '', ' ' ), $slug ) );
	}
}
