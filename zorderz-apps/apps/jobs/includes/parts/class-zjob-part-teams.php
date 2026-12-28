<?php
/**
 * ZJOB_Part_Teams — who works a line of work together, and which Projects are theirs.
 *
 * A TEAM is the business's own: a name and its people (option `zjob_project_teams`; Settings, Zorderz Jobs; org.yml
 * `project_teams`). There is none until the business names one. Its people come from Team Roles: chosen there by name, or
 * everybody marked Can for one of its abilities; else by their initials, which also cover the Projects of somebody who has no
 * account here any more.
 *
 * WHICH PROJECTS ARE A TEAM'S (ids_in(), one rule for the list and for one Project). Any of:
 *   - somebody of the team started it, wrote its estimate, or made or holds one of its jobs;
 *   - one of the team's initials is the salesperson's on a job, or stands on the estimate as "(AB)".
 *
 * WHAT IT IS FOR. Its people are suggested on its Projects (ZJOB_Project_People). The Projects list has a view for each
 * team: for its people, and for whoever may read every Project anyway. The view shows what they may see and nothing more.
 *
 * SEEING MORE is a setting of its own that starts off (option `zjob_teams_see`; rules.yml `jobs.teams_see_projects`): somebody
 * on a team may then open every Project of the team, whatever their role: the work, never the amounts, and never to act on it
 * (Zjob_Project_Visibility::REL_OVERSIGHT, for reading only).
 *
 * The shared device is on no team and is offered none. A Privacy View account's test Project belongs to no team.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Part_Teams {

	const OPTION     = 'zjob_project_teams';
	const SEE_OPTION = 'zjob_teams_see';
	const MAX        = 20;
	const MAX_IDS    = 5000;

	/** The name of a team's view in the Projects list: "team-<key>". */
	const VIEW = 'team-';

	/** @var array<string,mixed> this request */
	private static $memo = array();

	public static function init(): void {
		add_action( 'zjob_projects_tabs', array( __CLASS__, 'tabs' ) );
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			require_once dirname( __DIR__ ) . '/class-zjob-people-admin.php';
			ZJOB_People_Admin::init();
		}
	}

	public static function flush_memo(): void {
		self::$memo = array();
	}

	/* ── the teams ──────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Teams as they are stored: [ { key, label, people: user ids, codes: initials, can: an ability of Team Roles } ]. One
	 * without a name, or that could match nobody, is left out and named in $bad (its place in the list => why). PURE.
	 */
	public static function clean( $raw, array &$bad = array() ): array {
		$out = array();
		foreach ( is_array( $raw ) ? array_values( $raw ) : array() as $i => $t ) {
			$t     = is_array( $t ) ? $t : array();
			$label = trim( wp_strip_all_tags( is_scalar( $t['label'] ?? null ) ? (string) $t['label'] : '' ) );
			$key   = trim( strtolower( (string) preg_replace( '/[^a-z0-9]+/i', '_', is_scalar( $t['key'] ?? null ) && '' !== (string) $t['key'] ? (string) $t['key'] : $label ) ), '_' );
			$key   = substr( $key, 0, 32 );
			if ( '' === $label || '' === $key ) {
				$bad[ $i ] = __( 'a team needs a name', 'zorderz' );
				continue;
			}
			if ( isset( $out[ $key ] ) || count( $out ) >= self::MAX ) {
				$bad[ $i ] = isset( $out[ $key ] ) ? __( 'two teams have this key', 'zorderz' ) : sprintf( /* translators: %d: how many */ __( 'at most %d teams', 'zorderz' ), self::MAX );
				continue;
			}
			$ids   = array_values( array_unique( array_filter( array_map( 'intval', array_filter( (array) ( $t['people'] ?? array() ), 'is_numeric' ) ), static function ( $n ) { return $n > 0; } ) ) );
			$codes = array();
			foreach ( array_merge( (array) ( $t['codes'] ?? array() ), array_filter( (array) ( $t['people'] ?? array() ), static function ( $p ) { return is_string( $p ) && ! is_numeric( $p ); } ) ) as $c ) {
				$c = is_scalar( $c ) ? strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', (string) $c ) ) : '';
				if ( strlen( $c ) >= 2 && strlen( $c ) <= 4 ) {
					$codes[ $c ] = true;
				}
			}
			$can = is_scalar( $t['can'] ?? null ) ? (string) preg_replace( '/[^A-Za-z0-9_:.\-]/', '', (string) $t['can'] ) : '';
			if ( ! $ids && ! $codes && '' === $can ) {
				$bad[ $i ] = __( 'a team needs its people: their initials, or an ability of Team Roles', 'zorderz' );
				continue;
			}
			$out[ $key ] = array( 'key' => $key, 'label' => mb_substr( $label, 0, 60 ), 'people' => $ids, 'codes' => array_keys( $codes ), 'can' => substr( $can, 0, 120 ) );
		}
		return array_values( $out );
	}

	/** Every team, in the business's order. */
	public static function all(): array {
		if ( ! isset( self::$memo['all'] ) ) {
			self::$memo['all'] = self::clean( apply_filters( 'zjob_project_teams', get_option( self::OPTION, array() ) ) );
		}
		return self::$memo['all'];
	}

	/** A team's people. @return int[] */
	public static function members( array $team ): array {
		$k = 'members|' . $team['key'];
		if ( ! isset( self::$memo[ $k ] ) ) {
			$ids = $team['people'];
			foreach ( $team['codes'] as $code ) {
				$ids = array_merge( $ids, ZJOB_Project_People::code_holders( $code ) );
			}
			foreach ( '' !== $team['can'] ? (array) apply_filters( 'zdz_people_who_can', array(), $team['can'], array( 'learning' => false ) ) : array() as $p ) {
				$ids[] = (int) ( is_array( $p ) ? ( $p['user_id'] ?? 0 ) : 0 );
			}
			self::$memo[ $k ] = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ), static function ( $uid ) {
				return ZJOB_My_Next::is_person( $uid ) && get_userdata( $uid );
			} ) );
		}
		return self::$memo[ $k ];
	}

	/** The teams this person is on. */
	public static function of_person( int $uid ): array {
		return $uid <= 0 ? array() : array_values( array_filter( self::all(), static function ( $t ) use ( $uid ) {
			return in_array( $uid, self::members( $t ), true );
		} ) );
	}

	/* ── which Projects are a team's ────────────────────────────────────────────────────────────────────── */

	/**
	 * The Projects of these teams, the newest first, at most MAX_IDS; among $only when it is given. Empty when it could not be
	 * read: a team then gives nobody anything.
	 *
	 * @param array[]       $teams
	 * @param string[]|null $only
	 * @return string[]
	 */
	public static function ids_in( array $teams, ?array $only = null ): array {
		global $wpdb;
		$people = array();
		$codes  = array();
		foreach ( $teams as $t ) {
			$people = array_merge( $people, self::members( $t ) );
			$codes  = array_merge( $codes, $t['codes'] );
		}
		$people = array_values( array_unique( $people ) );
		foreach ( $people as $uid ) {
			$codes = array_merge( $codes, ZJOB_Scope::sp_codes_for( $uid ) );
		}
		$codes = array_values( array_unique( $codes ) );
		if ( ( ! $people && ! $codes ) || array() === $only || ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) || ! class_exists( 'ZJOB_DB' ) ) {
			return array();
		}
		$refs = Zdz_Flow_DB::refs();
		$ph   = implode( ',', array_fill( 0, count( $people ), '%d' ) );
		$cph  = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
		$any  = array();
		$args = array();
		$jobs = array();
		$est  = array();
		$ja   = array();
		$ea   = array();
		if ( $people ) {
			$any[]  = 'wi.id IN ( SELECT t.work_item_id FROM ' . Zdz_Flow_DB::transitions() . " t WHERE t.sequence = 1 AND t.actor_kind = 'user' AND t.actor_id IN ({$ph}) )";
			$args   = $people;
			$jobs[] = "j.created_by IN ({$ph}) OR j.assigned_user_id IN ({$ph})";
			$ja     = array_merge( $people, $people );
			$est[]  = "e.created_by IN ({$ph})";
			$ea     = $people;
		}
		if ( $codes ) {
			$jobs[] = "( j.sp_code <> '' AND UPPER( j.sp_code ) IN ({$cph}) )";
			$ja     = array_merge( $ja, $codes );
			foreach ( $codes as $c ) {
				$like  = '%(' . $wpdb->esc_like( $c ) . ')%';
				$est[] = 'e.items_json LIKE %s OR e.reference LIKE %s OR e.notes LIKE %s OR e.customer_name LIKE %s OR UPPER( e.salesperson ) = %s';
				$ea    = array_merge( $ea, array( $like, $like, $like, $like, $c ) );
			}
		}
		$any[] = "wi.id IN ( SELECT r.work_item_id FROM {$refs} r JOIN " . ZJOB_DB::table() . " j ON ( ( r.`system` = 'job' AND r.entity = 'handoff' AND j.id = CAST( r.external_id AS UNSIGNED ) ) OR ( r.`system` = 'estimate' AND r.entity = 'document' AND j.estimate_id = CAST( r.external_id AS UNSIGNED ) ) ) WHERE " . implode( ' OR ', $jobs ) . ' )';
		$args  = array_merge( $args, $ja );
		if ( class_exists( 'ZEST_DB' ) && is_callable( array( 'ZEST_DB', 'estimates_table' ) ) ) {
			$any[] = "wi.id IN ( SELECT r.work_item_id FROM {$refs} r JOIN " . ZEST_DB::estimates_table() . " e ON e.id = CAST( r.external_id AS UNSIGNED ) WHERE r.`system` = 'estimate' AND r.entity = 'document' AND ( " . implode( ' OR ', $est ) . ' ) )';
			$args  = array_merge( $args, $ea );
		}
		$one = '';
		if ( null !== $only ) {
			$one  = ' AND wi.id IN (' . implode( ',', array_fill( 0, count( $only ), '%s' ) ) . ')';
			$args = array_merge( $args, array_values( array_map( 'strval', $only ) ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the apps' own tables and fixed conditions; every value is a placeholder.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT wi.id FROM ' . Zdz_Flow_DB::work_items() . " wi WHERE wi.work_type = 'project' AND wi.tenant_id = %d AND ( " . implode( ' OR ', $any ) . " ){$one}" . ( class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::sql( 0 ) : '' ) . ' ORDER BY wi.created_at DESC LIMIT ' . self::MAX_IDS, array_merge( array( Zdz_Flow_DB::tenant_id() ), $args ) ) );
		return is_array( $rows ) && '' === (string) ( $wpdb->last_error ?? '' ) ? array_values( array_map( 'strval', $rows ) ) : array();
	}

	/** The teams an opened Project belongs to. */
	public static function of_project( array $project, array $jobs = array() ): array {
		unset( $jobs );
		$pid = (string) ( $project['id'] ?? '' );
		$k   = 'of|' . $pid;
		if ( ! isset( self::$memo[ $k ] ) ) {
			self::$memo[ $k ] = '' === $pid ? array() : array_values( array_filter( self::all(), static function ( $t ) use ( $pid ) {
				return (bool) self::ids_in( array( $t ), array( $pid ) );
			} ) );
		}
		return self::$memo[ $k ];
	}

	/* ── who may open what ──────────────────────────────────────────────────────────────────────────────── */

	/** May somebody on a team open every Project of the team? Off until the business says so. */
	public static function sees_on(): bool {
		return 1 === (int) get_option( self::SEE_OPTION, 0 );
	}

	/** The Projects this person may read because they are a team's of theirs. Empty while that is switched off. @return string[] */
	public static function seen_ids( int $uid ): array {
		if ( $uid <= 0 || ! self::sees_on() || ! ZJOB_My_Next::is_person( $uid ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return array();
		}
		$k = 'seen|' . $uid;
		if ( ! isset( self::$memo[ $k ] ) ) {
			$mine             = self::of_person( $uid );
			self::$memo[ $k ] = $mine ? self::ids_in( $mine ) : array();
		}
		return self::$memo[ $k ];
	}

	/** May this person read this Project because it is a team's of theirs? */
	public static function shows( int $uid, string $pid ): bool {
		return '' !== $pid && in_array( $pid, self::seen_ids( $uid ), true );
	}

	/* ── the views of the Projects list ─────────────────────────────────────────────────────────────────── */

	/** The teams whose view this person is offered: their own, then every other one for whoever may read every Project anyway. */
	public static function views( int $uid ): array {
		if ( $uid <= 0 || ! self::all() || ! ZJOB_My_Next::is_person( $uid ) || ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) ) {
			return array();
		}
		$mine = self::of_person( $uid );
		$all  = ! empty( ZJOB_Scope::for_user( $uid )['sees_all'] ) || Zjob_Project_Visibility::sees_all_basic( $uid );
		return array_values( array_column( array_merge( $mine, $all ? self::all() : array() ), null, 'key' ) );
	}

	/** The team a view of the list names, when this person is offered it, else null. */
	private static function of_view( int $uid, string $view ): ?array {
		foreach ( 0 === strpos( $view, self::VIEW ) ? self::views( $uid ) : array() as $t ) {
			if ( self::VIEW . $t['key'] === $view ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * The Projects of a team's view, for the list to keep to; null when $view is no team's. The ids only ever narrow the list:
	 * which of them this person sees is the list's own rule. A team they are not offered gives nothing.
	 *
	 * @return string[]|null
	 */
	public static function only( int $uid, string $view ): ?array {
		if ( 0 !== strpos( $view, self::VIEW ) ) {
			return null;
		}
		$t = self::of_view( $uid, $view );
		$k = 'view|' . $view;
		if ( $t && ! isset( self::$memo[ $k ] ) ) {
			self::$memo[ $k ] = self::ids_in( array( $t ) );
		}
		return $t ? self::$memo[ $k ] : array();
	}

	/** What the list is called in a team's view, '' for any other. */
	public static function label( int $uid, string $view ): string {
		return (string) ( self::of_view( $uid, $view )['label'] ?? '' );
	}

	/** One button a team, beside Mine and All I can see. */
	public static function tabs( $uid ): void {
		foreach ( self::views( (int) $uid ) as $t ) {
			echo '<button type="button" class="zprj-tab" data-view="' . esc_attr( self::VIEW . $t['key'] ) . '">' . esc_html( $t['label'] ) . '</button>';
		}
	}
}
