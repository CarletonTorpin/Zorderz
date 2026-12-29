<?php
/**
 * ZEST_Desk_People - the Document desk's part about people: who may use the desk, who sees which document, and who a
 * document is for (its salesperson).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_People {

	/** The administrators' choices of salesperson (FOR_OVERRIDE), read once for a list or a document. */
	private static $overrides_read = null;
	/** Display names read in this request: user id => name. */
	private static $names = array();
	/** Can anyone here be chosen by a salesperson code? null: not asked yet in this request. */
	private static $coded = null;

	/* ------------------------------------------------------------------ who may use the desk */

	/** Every role the person has. */
	private static function roles_of( int $uid ): array {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return ( $u && ! empty( $u->roles ) ) ? array_values( array_map( 'strval', (array) $u->roles ) ) : array();
	}

	/** The roles whose people get the desk: ROLES, less what the business takes off (it can add none, nor the shared device). */
	public static function roles(): array {
		$r = apply_filters( 'zest_desk_roles', self::ROLES );
		return is_array( $r ) ? array_values( array_intersect( self::ROLES, array_map( 'strval', $r ) ) ) : self::ROLES;
	}

	/** Is this account the shared device? Whichever of its roles says so; an answer that cannot be had counts as yes. */
	private static function is_kiosk( int $uid ): bool {
		try {
			return class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::is_kiosk( $uid ) : in_array( 'zdz_general', self::roles_of( $uid ), true );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** Is this account in Privacy View? An answer that cannot be had counts as yes. */
	private static function is_privacy_view( int $uid ): bool {
		try {
			if ( class_exists( 'ZEST_Privacy_View' ) ) {
				return (bool) ZEST_Privacy_View::on( $uid );
			}
			return class_exists( 'ZDZ_Privacy_View' ) && (bool) ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** Demo Mode shows an administrator the shared device's screens: then the desk is as closed to them as to it. */
	private static function in_demo(): bool {
		return class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && (bool) ZDZ_Kiosk_Demo::is_active();
	}

	/** Adds the desk to every team member's apps (it can only add: safe mode, denials and Privacy View were decided before). */
	public static function grant( $apps, $user_id = 0 ) {
		$apps = is_array( $apps ) ? $apps : array();
		$uid  = (int) $user_id;
		if ( $uid > 0 && ! in_array( self::APP_ID, $apps, true ) && self::on() && ! self::is_kiosk( $uid ) && array_intersect( self::roles_of( $uid ), self::roles() ) ) {
			$apps[] = self::APP_ID;
		}
		return $apps;
	}

	/** May this person use the desk at all? */
	public static function may_use( int $uid ): bool {
		if ( $uid <= 0 || ! self::on() || self::is_privacy_view( $uid ) || self::is_kiosk( $uid ) || self::in_demo() ) {
			return false;   // the shared device is never a person
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return (bool) ZDZ_Plugin_API::user_can_access_app( $uid, self::APP_ID );
		}
		return (bool) array_intersect( self::roles_of( $uid ), self::roles() ) || user_can( $uid, 'manage_options' );
	}

	/** An administrator of the desk: the site's administrators, owners and admins (by the first role, as the platform reads it). */
	public static function is_admin( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( user_can( $uid, 'manage_options' ) ) {
			return true;
		}
		$role = self::roles_of( $uid )[0] ?? '';
		return class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_admin_role' )
			? (bool) ZDZ_User_Roles::is_admin_role( $role )
			: in_array( $role, array( 'administrator', 'zdz_owner', 'zdz_admin' ), true );
	}

	/* ------------------------------------------------------------------ who sees what */

	/** The platform's data permission "see other people's data". */
	private static function sees_others( int $uid ): bool {
		return ! class_exists( 'ZDZ_Data_Permissions' ) || ! method_exists( 'ZDZ_Data_Permissions', 'can' ) || (bool) ZDZ_Data_Permissions::can( $uid, 'view_others_data' );
	}

	/** The roles the business lets see every document besides the default tier (never one outside ROLES). */
	public static function see_all_roles(): array {
		$r = get_option( self::SEE_ALL_ROLES, array() );
		$r = apply_filters( 'zest_desk_see_all_roles', is_array( $r ) ? $r : array() );
		return is_array( $r ) ? array_values( array_intersect( self::ROLES, array_map( 'strval', $r ) ) ) : array();
	}

	/**
	 * Does this person see every document of the desk? Administrators, owners and the office, each with "see other people's
	 * data"; and anyone whose role the business named. Everyone else sees what they made and what is for them.
	 */
	public static function sees_all( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		$roles = self::roles_of( $uid );
		if ( array_intersect( $roles, self::see_all_roles() ) ) {
			return true;
		}
		return ( self::is_admin( $uid ) || in_array( 'zdz_operator', $roles, true ) ) && self::sees_others( $uid );
	}

	/** Estimates' administrator tier (with "see other people's data"); with $office the office too. Never in Privacy View. */
	private static function estimates_admin_tier( int $uid, bool $office = false ): bool {
		if ( $uid <= 0 || self::is_privacy_view( $uid ) || ! class_exists( 'ZEST_Salesperson' ) ) {
			return false;
		}
		return ZEST_Salesperson::is_admin_tier( $uid ) || ( $office && in_array( 'zdz_operator', self::roles_of( $uid ), true ) && self::sees_others( $uid ) );
	}

	/** Who sees every document that began in the billing system: Estimates' administrator tier and the office. */
	public static function old_sees_all( int $uid ): bool {
		return self::estimates_admin_tier( $uid, true );
	}

	/** Is this Estimates row this person's, by Estimates' own rule? */
	public static function owns_row( int $uid, array $row ): bool {
		return $uid > 0 && class_exists( 'ZEST_Salesperson' ) && ZEST_Salesperson::owned_by( $row, $uid );
	}

	/** May this person use Estimates itself? Without the platform to ask: no. */
	private static function has_estimates( int $uid ): bool {
		if ( $uid <= 0 || ! class_exists( 'ZDZ_Plugin_API' ) || ! method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Plugin_API::user_can_access_app( $uid, defined( 'ZEST_APP_ID' ) ? ZEST_APP_ID : 'estimate-creator' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public static function may_use_estimates( int $uid ): bool {
		return self::has_estimates( $uid );
	}

	/**
	 * Is this store row a linked record: a document of the billing system, re-sent or paid on from the desk? By its number
	 * alone (its month part is none of a year's: a day's own number never reads so), also where ZEST_Desk_Old is not there:
	 * such a record is then shown to nobody.
	 */
	private static function is_linked_row( array $row ): bool {
		$n = (string) ( $row['number'] ?? '' );
		if ( class_exists( 'ZEST_Desk_Old' ) ) {
			return ZEST_Desk_Old::is_linked_number( $n );
		}
		return ZEST_Docs_Gate::is_temp_number( $n ) && ( '00' === substr( $n, 7, 2 ) || (int) substr( $n, 7, 2 ) >= 13 );
	}

	/** May this person see the billing system's document this linked record stands for ({ kind, id })? null: not read just now. */
	private static function sees_linked( int $uid, array $old ): ?bool {
		if ( ! class_exists( 'ZEST_Desk_Old' ) ) {
			return false;
		}
		return 'estimate' === (string) $old['kind'] ? ZEST_Desk_Old::may_see_estimate( $uid, (string) $old['id'] ) : ZEST_Desk_Old::may_see_invoice( $uid, (string) $old['id'] );
	}

	/**
	 * What a document of the desk was made from, as it is sealed in the body (from_old { kind: estimate | none | unknown, id })
	 * and in the label ({ k: e | n | u, id }): the billing system's estimate id; '' nothing older; '?' an estimate the app
	 * cannot name. Every save seals an answer; a document that carries none reads as '?', never as "made from nothing".
	 */
	private static function origin_of( array $sealed ): string {
		$o  = is_array( $sealed['from_old'] ?? null ) ? $sealed['from_old'] : array();
		$k  = (string) ( $o['kind'] ?? ( $o['k'] ?? '' ) );
		$id = (string) ( $o['id'] ?? '' );
		if ( in_array( $k, array( 'estimate', 'e' ), true ) && self::fb_id_ok( $id ) ) {
			return $id;
		}
		return in_array( $k, array( 'none', 'n' ), true ) ? '' : '?';
	}

	/** That answer as the body ($label false) or the label keeps it. */
	private static function origin_seal( string $origin, bool $label ): array {
		if ( '' === $origin ) {
			return $label ? array( 'k' => 'n' ) : array( 'kind' => 'none' );
		}
		if ( '?' === $origin ) {
			return $label ? array( 'k' => 'u' ) : array( 'kind' => 'unknown' );
		}
		return $label ? array( 'k' => 'e', 'id' => $origin ) : array( 'kind' => 'estimate', 'id' => $origin );
	}

	/** May this person see the billing system's estimate with this id? null: it could not be read just now. */
	private static function sees_estimate( int $uid, string $fb_id ): ?bool {
		return class_exists( 'ZEST_Desk_Old' ) ? ZEST_Desk_Old::may_see_estimate( $uid, $fb_id ) : false;
	}

	/**
	 * May this person see this document (not a linked record), once the desk's own rule let them this far? A document made
	 * from an estimate of the billing system follows that estimate: whoever may see it, the salesperson the document is for,
	 * and the owner, administrators and the office; for one the app cannot name, its maker in place of the first. null when
	 * that could not be read just now.
	 */
	private static function sees_origin( int $uid, array $row, array $sealed ): ?bool {
		if ( self::old_sees_all( $uid ) || ( $uid > 0 && self::counts_for( (string) ( $row['id'] ?? '' ), $sealed, (int) ( $row['created_by'] ?? 0 ) ) === $uid ) ) {
			return true;
		}
		$origin = self::origin_of( $sealed );
		if ( '' === $origin ) {
			return true;
		}
		return '?' === $origin ? (int) ( $row['created_by'] ?? 0 ) === $uid : self::sees_estimate( $uid, $origin );
	}

	/**
	 * Who may make someone else the salesperson of a document made from an estimate of the billing system: the owner,
	 * administrators and the office, or someone who may see that estimate; never its salesperson as such. Ends the request
	 * for anyone else.
	 */
	private static function may_hand_on_or_fail( int $uid, string $origin ): void {
		if ( '' === $origin || self::old_sees_all( $uid ) ) {
			return;
		}
		$ok = '?' === $origin ? false : self::sees_estimate( $uid, $origin );
		if ( null === $ok ) {
			self::read_failed();
		}
		if ( ! $ok ) {
			self::fail( __( 'This document was made from an estimate of the billing system. Only the owner, an administrator, the office or someone who may see that estimate can choose someone else for it.', 'zorderz' ), 200, 'for_not_yours' );
		}
	}

	/* ------------------------------------------------------------------ people */

	private static function name_of( int $uid ): string {
		if ( ! isset( self::$names[ $uid ] ) ) {
			$u                   = $uid > 0 ? get_userdata( $uid ) : null;
			self::$names[ $uid ] = $u ? (string) $u->display_name : '';
		}
		return self::$names[ $uid ];
	}

	public static function person_name( int $uid ): string {
		return self::name_of( $uid );
	}

	/** A person's code as the business's paperwork reads one (2 to 4 letters), or ''. */
	private static function initials_of( int $uid ): string {
		return class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::initials_of( $uid ) : '';
	}

	/** Codes that name nobody on this business's paperwork (reserved words), so nobody can be credited by one. */
	private static function names_nobody( string $code ): bool {
		return class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'reserved_tokens' ) && in_array( $code, ZDZ_Doc_Conventions::reserved_tokens(), true );
	}

	/** The accounts with something typed as their salesperson code. */
	private static function users_with_code(): array {
		return array_map( static function ( $u ): int {
			return (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
		}, (array) get_users( array( 'meta_key' => 'zdz_user_initials', 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => 500 ) ) );
	}

	/** This person's code when it can credit them: '' without one, and for one that names nobody. */
	private static function credit_code( int $uid ): string {
		$ini = self::initials_of( $uid );
		return '' === $ini || self::names_nobody( $ini ) ? '' : $ini;
	}

	/**
	 * The people a document can be for: every user with a salesperson code, as [ { uid, name, initials, paren } ], by name.
	 * Never an account in Privacy View, never the shared device, never a code that names nobody. No customer data. Empty in a
	 * business where nobody has a code: uses_codes().
	 */
	public static function people_for(): array {
		$out = array();
		foreach ( self::users_with_code() as $id ) {
			$p = $id > 0 && ! isset( $out[ $id ] ) ? self::person_for( $id ) : null;
			if ( $p ) {
				$out[ $id ] = $p;
			}
		}
		usort( $out, static function ( $a, $b ) {
			$c = strcasecmp( $a['name'], $b['name'] );
			return 0 !== $c ? $c : $a['uid'] <=> $b['uid'];
		} );
		return $out;
	}

	/**
	 * Is there anyone a document can be for (asked once a request)? No: a one-person shop, or a business that gives nobody a
	 * code. Then nobody is asked whom a document is for, none is refused for it, and its maker counts. From the first code on,
	 * every new document is for someone on the list. A list that could not be read is never taken for "nobody".
	 */
	public static function uses_codes(): bool {
		global $wpdb;
		if ( null === self::$coded ) {
			$earlier          = (string) ( $wpdb->last_error ?? '' );
			$wpdb->last_error = '';   // a query that failed before this one says nothing about the list
			$ids              = self::users_with_code();
			self::$coded      = ! $ids && '' !== (string) $wpdb->last_error;
			$wpdb->last_error = '' !== (string) $wpdb->last_error ? $wpdb->last_error : $earlier;
			foreach ( $ids as $id ) {
				if ( null !== self::person_for( $id ) ) {
					self::$coded = true;
					break;
				}
			}
		}
		return self::$coded;
	}

	/**
	 * Where nobody has a code: this user as a document's salesperson, by name ({ uid, name, initials '', paren '' }). Null
	 * where codes are in use, for nobody, for an account in Privacy View and for the shared device.
	 */
	public static function without_code( int $uid ): ?array {
		$p = self::uses_codes() ? null : self::by_name( $uid );
		return null === $p ? null : $p + array( 'paren' => '' );
	}

	/** One person of that list, or null when this user is not on it. */
	private static function person_for( int $uid ): ?array {
		$ini = $uid > 0 ? self::credit_code( $uid ) : '';
		$p   = '' !== $ini ? self::by_name( $uid ) : null;
		return null === $p ? null : array(
			'uid'      => $uid,
			'name'     => $p['name'],
			'initials' => $ini,
			'paren'    => trim( (string) get_user_meta( $uid, 'zdz_user_parenthetical', true ) ),
		);
	}

	/** This user by name alone, { uid, name, initials '' }; null for nobody, an account in Privacy View and the shared device. */
	private static function by_name( int $uid ): ?array {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u && ! self::is_privacy_view( $uid ) && ! self::is_kiosk( $uid ) ? array( 'uid' => $uid, 'name' => (string) $u->display_name, 'initials' => '' ) : null;
	}

	/**
	 * A document's salesperson for the screens: { uid, name, initials, on_list }. Someone no longer on the list is shown as
	 * they are, on_list false, so the screen can say so; null only for no one.
	 */
	private static function for_info( int $uid ): ?array {
		$p = $uid > 0 ? self::person_for( $uid ) : null;
		if ( $p ) {
			return array( 'uid' => $p['uid'], 'name' => $p['name'], 'initials' => $p['initials'], 'on_list' => true );
		}
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? array( 'uid' => $uid, 'name' => (string) $u->display_name, 'initials' => self::initials_of( $uid ), 'on_list' => false ) : null;
	}

	/** Every user's code, once each, sorted: the editor warns about a "(AB)" in a line that would be read as someone's. */
	private static function codes(): array {
		$out = array();
		foreach ( self::users_with_code() as $id ) {
			$ini = self::initials_of( $id );
			if ( '' !== $ini ) {
				$out[ $ini ] = true;
			}
		}
		$out = array_map( 'strval', array_keys( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/** The person the form asked for (for_uid): 0 when none was chosen or nobody can be, -1 when what came is not a user id. */
	private static function for_asked(): int {
		$v = trim( self::arg( 'for_uid', 20 ) );
		if ( '' === $v || '0' === $v || ! self::uses_codes() ) {
			return 0;
		}
		return preg_match( '/^[1-9]\d{0,9}\z/', $v ) ? (int) $v : -1;
	}

	/** Not someone a document can be for: the refusal carries the list as it is now, so the screen can redraw it. */
	private static function fail_for_invalid(): void {
		self::fail( __( 'That person cannot be chosen. Choose who this is for from the list.', 'zorderz' ), 200, 'for_invalid', array( 'people' => self::people_for() ) );
	}

	/* ------------------------------------------------------------------ whom a document is for */

	/** The person named on the document itself (its body's for.uid, its label's for), 0 when none. */
	private static function for_of( array $sealed ): int {
		$f = $sealed['for'] ?? 0;
		return is_array( $f ) ? (int) ( $f['uid'] ?? 0 ) : (int) $f;
	}

	/** Whom it is for in effect: an administrator's choice first, else the person on the document. */
	private static function for_now( string $id, array $sealed ): int {
		$o = self::override_now( $id );
		return $o > 0 ? $o : self::for_of( $sealed );
	}

	/** Whom it counts for: for_now(), else, where nobody has a code, its maker. */
	private static function counts_for( string $id, array $sealed, int $maker ): int {
		$uid = self::for_now( $id, $sealed );
		return 0 === $uid && ! self::uses_codes() ? $maker : $uid;
	}

	/** The administrator's choice for this document as this request read them (one read for a whole list): a user id, or 0. */
	private static function override_now( string $id ): int {
		if ( null === self::$overrides_read ) {
			self::$overrides_read = self::overrides();
		}
		return '' !== $id && is_numeric( self::$overrides_read[ $id ] ?? null ) ? max( 0, (int) self::$overrides_read[ $id ] ) : 0;
	}

	/** Every administrator's choice, read past this request's options cache (another request may have written it since). */
	private static function overrides(): array {
		wp_cache_delete( self::FOR_OVERRIDE, 'options' );
		$all = get_option( self::FOR_OVERRIDE, array() );
		return is_array( $all ) ? $all : array();
	}

	private static function save_overrides( array $all ): void {
		if ( count( $all ) > self::FOR_OVERRIDE_MAX ) {
			$all = array_slice( $all, - self::FOR_OVERRIDE_MAX, null, true );
		}
		update_option( self::FOR_OVERRIDE, $all, false );
		self::$overrides_read = null;
	}

	/** The administrator's choice for this document, read again now: a user id, or 0. */
	private static function override_of( string $id ): int {
		$all = self::overrides();
		return is_numeric( $all[ $id ] ?? null ) ? max( 0, (int) $all[ $id ] ) : 0;
	}

	/** Takes back this request's own write of $wrote: what was there before returns, unless a newer choice was made since. */
	private static function put_back_override( string $id, int $wrote, $before ): void {
		$all = self::overrides();
		if ( (int) ( $all[ $id ] ?? 0 ) !== $wrote ) {
			return;
		}
		if ( null === $before ) {
			unset( $all[ $id ] );
		} else {
			$all[ $id ] = $before;
		}
		self::save_overrides( $all );
	}

	/** Takes the administrator's choice off, only while it still is $expect; answers $expect when it did, else 0. */
	private static function clear_override( string $id, int $expect ): int {
		$all = self::overrides();
		if ( $expect <= 0 || (int) ( $all[ $id ] ?? 0 ) !== $expect ) {
			return 0;
		}
		unset( $all[ $id ] );
		self::save_overrides( $all );
		return $expect;
	}

	/**
	 * The salesperson this document will go to the billing system with: { uid, name, initials, how }, or null when nobody
	 * can be credited. The first of these that is set decides, with no falling through to the next: an administrator's choice,
	 * the person the document is for, its maker (only a document with no `for` at all). The deciding person must be on the
	 * list (people_for()); where nobody has a code, whoever it is counts by name (`initials` ''). With a billing system
	 * connected and codes in use its own sender answers (ZEST_Desk_Catchup), by the same rule.
	 */
	private static function salesperson_of( string $id, $for, $made_by ): ?array {
		$coded = self::uses_codes();
		if ( $coded && is_callable( array( 'ZEST_Desk_Catchup', 'salesperson' ) ) && self::billing_connected() ) {
			try {
				$s = ZEST_Desk_Catchup::salesperson( array( 'for' => $for, 'made_by' => $made_by ), array( 'id' => $id ) );
			} catch ( \Throwable $e ) {
				return null;
			}
			if ( ! is_array( $s ) || (int) ( $s['uid'] ?? 0 ) <= 0 ) {
				return null;
			}
			return array( 'uid' => (int) $s['uid'], 'name' => (string) ( $s['name'] ?? '' ), 'initials' => (string) ( $s['initials'] ?? '' ), 'how' => (string) ( $s['how'] ?? '' ) );
		}
		$over = self::override_now( $id );
		if ( $over > 0 ) {
			list( $uid, $how ) = array( $over, 'override' );
		} elseif ( null !== $for ) {
			list( $uid, $how ) = array( is_array( $for ) ? (int) ( $for['uid'] ?? 0 ) : 0, 'for' );   // one that names nobody: never the maker in its place
		} else {
			list( $uid, $how ) = array( is_array( $made_by ) ? (int) ( $made_by['id'] ?? 0 ) : 0, 'maker' );
		}
		$p = $coded ? self::person_for( $uid ) : self::without_code( $uid );
		return $p ? array( 'uid' => $uid, 'name' => $p['name'], 'initials' => $p['initials'], 'how' => $how ) : null;
	}

	/** Who changed a document's salesperson, by ids and the number only; and when the save took an administrator's choice off. */
	private static function log_for_change( int $by, string $number, int $from, int $to, int $cleared = 0 ): void {
		if ( $from === $to && $cleared <= 0 ) {
			return;
		}
		self::audit( $by, 'for_changed', self::safe_number( $number ) . ' For changed from ' . ( $from > 0 ? (string) $from : 'none' ) . ' to ' . (string) $to
			. ( $cleared > 0 ? '; the administrator\'s choice (' . $cleared . ') was cleared' : '' ), array( 'number' => self::safe_number( $number ), 'from' => $from, 'to' => $to, 'cleared' => $cleared ) );
	}
}
