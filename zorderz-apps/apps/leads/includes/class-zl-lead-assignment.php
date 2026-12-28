<?php
/**
 * ZL_Lead_Assignment: whose lead it is, and who may act on it.
 *
 * A lead's owner is a user of the app (assigned_user_id), put there by an administrator or an operator, or when a search is
 * filed as a group. This app decides it: a read of the CRM never changes it, and the app works with no CRM login at all.
 * Where the lead stands in the sales pipeline is the CRM's to know.
 *
 * An administrator or an operator may act on any lead, a salesperson only on their own (current_user_can_act_on_lead()),
 * and the shared device on none: it is not a person.
 *
 * A salesperson's CODE is the letters by which the CRM and the settings page know them; resolve_code_to_user() finds the
 * user it stands for.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Assignment {

	/** Roles that may see/act on ALL leads (not just their own). */
	const ADMIN_ROLES = array( 'zdz_owner', 'zdz_admin', 'zdz_operator', 'administrator' );

	/* ═══════════════════════════════════════════════════════════════════════
	 * ROLE / GATE HELPERS
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Is this user an admin/operator for lead purposes (sees everything)?
	 *
	 * @param int|null $user_id Defaults to current user.
	 * @return bool
	 */
	public static function is_lead_admin( $user_id = null ): bool {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		// manage_options always counts.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		foreach ( (array) $user->roles as $r ) {
			if ( in_array( $r, self::ADMIN_ROLES, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is this user the shared device (the platform's trait, ZDZ_User_Roles::is_shared_device(), or its role), or is
	 * this device in Demo Mode? A kiosk is never treated as an individual salesperson, so per-user lead views are
	 * hidden.
	 *
	 * @param int|null $user_id
	 * @return bool
	 */
	public static function is_kiosk( $user_id = null ): bool {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( $user_id > 0 && $user_id === (int) get_current_user_id() && class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active() ) {
			return true;
		}
		if ( $user_id > 0 && class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( (int) $user_id ) ) {
			return true;
		}
		$user = $user_id ? get_userdata( $user_id ) : null;
		return $user && in_array( 'zdz_general', (array) $user->roles, true );
	}

	/**
	 * THE OWNERSHIP GATE. May $user_id act on lead $lead_id?
	 *  - kiosk            → never (no per-user acting on the shared device)
	 *  - admin/operator   → yes, any lead
	 *  - salesperson      → only if the lead is assigned to them
	 *
	 * @param int      $lead_id
	 * @param int|null $user_id Defaults to current user.
	 * @return bool
	 */
	public static function current_user_can_act_on_lead( int $lead_id, $user_id = null ): bool {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id || $lead_id <= 0 ) {
			return false;
		}
		if ( self::is_kiosk( $user_id ) ) {
			return false;
		}
		if ( self::is_lead_admin( $user_id ) ) {
			return true;
		}
		// Salesperson: must own the lead.
		return self::get_lead_owner( $lead_id ) === $user_id;
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * READ
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * The WP user id a lead is assigned to (0 if unassigned / not found).
	 *
	 * @param int $lead_id
	 * @return int
	 */
	public static function get_lead_owner( int $lead_id ): int {
		global $wpdb;
		$val = $wpdb->get_var( $wpdb->prepare(
			"SELECT assigned_user_id FROM {$wpdb->prefix}zl_leads WHERE id = %d",
			$lead_id
		) );
		return $val ? (int) $val : 0;
	}

	/**
	 * Count a user's assigned leads, optionally only "new today" / only pending.
	 * Used by the dashboard action-items tile.
	 *
	 * @param int   $user_id
	 * @param array $opts { new_today?:bool, pending_only?:bool }
	 * @return int
	 */
	public static function count_assigned( int $user_id, array $opts = array() ): int {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return 0;
		}
		// A dropped lead is never counted, nor one of a Privacy View account's test (except for that account).
		$where = array( 'assigned_user_id = %d', "contact_status <> 'dropped'",
			"NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}zl_batches bt WHERE bt.id = {$wpdb->prefix}zl_leads.batch_id AND bt.pv_test > 0 AND bt.pv_test <> %d )" );
		$args  = array( $user_id, $user_id );

		if ( ! empty( $opts['pending_only'] ) ) {
			$where[] = "contact_status = 'pending'";
		}
		if ( ! empty( $opts['new_today'] ) ) {
			// since midnight where the site is; assigned_at is kept in UTC
			$midnight_local = current_time( 'Y-m-d' ) . ' 00:00:00';
			$midnight_utc   = get_gmt_from_date( $midnight_local );
			$where[]        = 'assigned_at >= %s';
			$args[]         = $midnight_utc;
		}

		$sql = "SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE " . implode( ' AND ', $where );
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WRITE (explicit assignment — admin/operator only)
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * Assign one or more leads to an app user. Authoritative, explicit, audited.
	 *
	 * Caller MUST have already verified the actor is a lead admin (the AJAX
	 * handler does this); this method also re-checks defensively.
	 *
	 * @param int[] $lead_ids       Local lead ids to assign.
	 * @param int   $assignee_id    The WP user to assign them to (0 = unassign).
	 * @param int   $actor_id       The admin doing the assigning (for audit).
	 * @return array { success:bool, assigned:int, error:string }
	 */
	public static function assign( array $lead_ids, int $assignee_id, int $actor_id = 0 ): array {
		global $wpdb;

		$actor_id = $actor_id ?: get_current_user_id();
		if ( ! self::is_lead_admin( $actor_id ) ) {
			return array( 'success' => false, 'assigned' => 0, 'error' => 'forbidden' );
		}

		$lead_ids = array_values( array_unique( array_filter( array_map( 'intval', $lead_ids ) ) ) );
		if ( empty( $lead_ids ) ) {
			return array( 'success' => false, 'assigned' => 0, 'error' => 'no_leads' );
		}

		// Unassign path (assignee 0): clear the columns.
		if ( $assignee_id <= 0 ) {
			$assigned = 0;
			foreach ( $lead_ids as $lid ) {
				$assigned += (int) $wpdb->update(
					$wpdb->prefix . 'zl_leads',
					array( 'assigned_user_id' => null, 'assigned_at' => null, 'assigned_by' => $actor_id ),
					array( 'id' => $lid ),
					array( '%d', '%s', '%d' ),
					array( '%d' )
				);
			}
			return array( 'success' => true, 'assigned' => $assigned, 'error' => '' );
		}

		// Validate the assignee is a real user who can use the Leads app.
		$assignee = get_userdata( $assignee_id );
		if ( ! $assignee ) {
			return array( 'success' => false, 'assigned' => 0, 'error' => 'bad_assignee' );
		}

		$now_utc  = current_time( 'mysql', true );
		$assigned = 0;
		foreach ( $lead_ids as $lid ) {
			$ok = $wpdb->update(
				$wpdb->prefix . 'zl_leads',
				array(
					'assigned_user_id' => $assignee_id,
					'assigned_at'      => $now_utc,
					'assigned_by'      => $actor_id,
				),
				array( 'id' => $lid ),
				array( '%d', '%s', '%d' ),
				array( '%d' )
			);
			if ( $ok ) {
				$assigned++;
			}
		}

		// the platform's audit log
		if ( $assigned > 0 && class_exists( '\Zorderz\ZDZ_Admin_Dashboard' )
			&& method_exists( '\Zorderz\ZDZ_Admin_Dashboard', 'log_action' ) ) {
			\Zorderz\ZDZ_Admin_Dashboard::log_action(
				$actor_id,
				'lead_assignment',
				sprintf( 'Assigned %d lead(s) to %s (#%d)', $assigned, $assignee->display_name, $assignee_id ),
				'leads',
				array( 'lead_ids' => $lead_ids, 'assignee_id' => $assignee_id )
			);
		}

		// Notify (busts the assignee's cached dashboard counts, etc.).
		if ( $assigned > 0 ) {
			do_action( 'zl_leads_assigned', $assignee_id, $lead_ids );
		}

		return array( 'success' => true, 'assigned' => $assigned, 'error' => '' );
	}

	/**
	 * Give leads to somebody, or take them from whoever has them ($assignee 0), with everything that follows: a dropped lead is
	 * left out, each lead's trail says from whom to whom, and the CRM is told where it is told of assignments. The app's Assign
	 * and the chat's both come here.
	 *
	 * @param int[] $lead_ids
	 * @return array { success:bool, assigned:int, error:string }
	 */
	public static function give( array $lead_ids, int $assignee, int $actor ): array {
		global $wpdb;
		$no = static function ( string $error ): array {
			return array( 'success' => false, 'assigned' => 0, 'error' => $error );
		};
		if ( ! self::is_lead_admin( $actor ) ) {
			return $no( __( 'Only administrators and operators can assign leads.', 'zorderz' ) );
		}

		// Who each lead had (its event says from whom to whom).
		$before = array();
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $lead_ids ) ) ) ), 500 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT id, batch_id, assigned_user_id FROM {$wpdb->prefix}zl_leads WHERE contact_status <> 'dropped' AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
				...$chunk ), ARRAY_A ) as $r ) {
				$before[ (int) $r['id'] ] = $r;
			}
		}
		$lead_ids = array_values( array_intersect( array_map( 'intval', $lead_ids ), array_keys( $before ) ) );

		// A Privacy View account assigns only its own test's leads, to itself or its administrator; and nobody gives a lead to
		// such an account.
		if ( ZL_Lead_Groups::pv_on( $actor ) ) {
			if ( ! ZL_Lead_Groups::pv_may_assign( $before, $assignee, $actor ) ) {
				return $no( __( 'This account works only with its own test searches.', 'zorderz' ) );
			}
		} elseif ( $assignee > 0 && ZL_Lead_Groups::pv_on( $assignee ) ) {
			return $no( __( 'Pick someone who uses the app.', 'zorderz' ) );
		}

		$result = self::assign( $lead_ids, $assignee, $actor );
		if ( empty( $result['success'] ) ) {
			return $result;
		}
		if ( (int) $result['assigned'] > 0 ) {
			ZL_Lead_Groups::on_assign( $before, $assignee, $actor );
			if ( $assignee > 0 && function_exists( 'zl_usage' ) ) {
				// One per press, whatever the number of leads; an unassign (0) is not an assignment, and a person's id is not an
				// item's number, so no number.
				zl_usage( 'leads_assigned' );
			}
		}
		return $result;
	}

	/**
	 * The people leads can be given to, by name: whoever works leads and is a person of the business's own.
	 *
	 * @return array<int,object> users
	 */
	public static function people(): array {
		return array_values( array_filter( (array) get_users( array(
			'role__in' => array( 'zdz_owner', 'zdz_admin', 'zdz_operator', 'zdz_sales' ),
			'orderby'  => 'display_name',
			'order'    => 'ASC',
			'number'   => 200,
		) ), static function ( $u ): bool {
			// a Privacy View account and the shared device are never given leads
			return ! ZL_Lead_Groups::pv_on( (int) $u->ID ) && ! self::is_kiosk( (int) $u->ID );
		} ) );
	}

	/**
	 * Whom words name: "me", a salesperson's code, a whole name, or a first name only one of them has. Never a guess.
	 *
	 * @return array{ id:int, name:string, among:string[] } id 0 when nobody is meant for sure; among: the names it could be
	 */
	public static function person_named( string $words, int $asker ): array {
		$words  = trim( (string) preg_replace( '/\s+/u', ' ', $words ) );
		$people = self::people();
		$yes    = static function ( $u ): array {
			return array( 'id' => (int) $u->ID, 'name' => (string) $u->display_name, 'among' => array() );
		};
		$fits   = array();
		foreach ( '' !== $words ? $people : array() as $u ) {
			if ( preg_match( '/^(?:me|myself|i)$/i', $words ) ? (int) $u->ID === $asker : 0 === strcasecmp( trim( (string) $u->display_name ), $words ) ) {
				return $yes( $u );
			}
		}
		if ( preg_match( '/^[\p{L}\p{N}]{1,5}$/u', $words ) ) {
			$id = self::resolve_code_to_user( strtoupper( $words ), true );
			foreach ( $people as $u ) {
				if ( $id > 0 && (int) $u->ID === $id ) {
					return $yes( $u );
				}
			}
		}
		foreach ( '' !== $words ? $people : array() as $u ) {
			$name = trim( (string) $u->display_name );
			if ( 0 === strcasecmp( (string) strtok( $name, ' ' ), $words ) || 0 === stripos( $name, $words . ' ' ) ) {
				$fits[] = $u;
			}
		}
		if ( 1 === count( $fits ) ) {
			return $yes( $fits[0] );
		}
		return array( 'id' => 0, 'name' => '', 'among' => array_map( static function ( $u ) {
			return (string) $u->display_name;
		}, $fits ? $fits : $people ) );
	}

	/* ═══════════════════════════════════════════════════════════════════════
	 * WHO A CODE STANDS FOR
	 * ═══════════════════════════════════════════════════════════════════════ */

	/**
	 * The user a salesperson's code stands for, or 0:
	 *   1. the one whose own Leads code it is ('zl_salesperson_code');
	 *   2. else the one whose initials it is ('zdz_salesperson_initials'), then whose party code ('zdz_party_code');
	 *   3. else the one ZL_Lead_Interaction::resolve_salesperson_code() finds it for, by login or display name.
	 *
	 * @param string $code
	 * @param bool   $exact Only by the code on the person's own account (1 and 2): what decides whose a search is to file or
	 *                      delete, since login and display names can be changed.
	 * @return int WP user id, or 0.
	 */
	public static function resolve_code_to_user( string $code, bool $exact = false ): int {
		$code = trim( $code );
		if ( $code === '' ) {
			return 0;
		}

		$users = get_users( array(
			'meta_key'   => 'zl_salesperson_code',
			'meta_value' => $code,
			'number'     => 1,
			'fields'     => 'ID',
		) );
		if ( ! empty( $users ) ) {
			return (int) $users[0];
		}

		foreach ( array( 'zdz_salesperson_initials', 'zdz_party_code' ) as $key ) {
			$users = get_users( array(
				'meta_key'   => $key,
				'meta_value' => $code,
				'number'     => 1,
				'fields'     => 'ID',
			) );
			if ( ! empty( $users ) ) {
				return (int) $users[0];
			}
		}

		if ( ! $exact && class_exists( 'ZL_Lead_Interaction' )
			&& method_exists( 'ZL_Lead_Interaction', 'resolve_salesperson_code' ) ) {
			$candidates = get_users( array( 'fields' => 'ID', 'number' => 200 ) );
			foreach ( $candidates as $uid ) {
				$uid = (int) $uid;
				$resolved = (string) ZL_Lead_Interaction::resolve_salesperson_code( $uid );
				if ( $resolved !== '' && strcasecmp( $resolved, $code ) === 0 ) {
					return $uid;
				}
			}
		}

		return 0;
	}

}
