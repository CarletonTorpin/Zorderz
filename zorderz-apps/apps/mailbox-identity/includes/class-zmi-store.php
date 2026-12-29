<?php
/**
 * ZMI_Store: a person's mailbox identity, the business's shared mailboxes, and this app's settings.
 *
 *   user meta `zmi_mailbox_identity`   { upn, oid, aliases[] }: the primary mailbox, its id in Microsoft 365 when it was
 *                                      read from there, and the other addresses
 *   option `zmi_service_mailboxes`     the shared mailboxes (a support inbox)
 *
 * Every write goes through here (the profile, the import, "Pull from Microsoft"), so one rule holds: an address belongs
 * to at most one account, and a shared mailbox is never also a person's address.
 *
 * @package Zorderz\Mailbox_Identity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZMI_Store {

	const META_IDENTITY   = 'zmi_mailbox_identity';
	const OPT_SERVICE      = 'zmi_service_mailboxes';
	const OPT_DOMAINS      = 'zmi_internal_domains';                // the business's own domains; blank: the Business Profile's
	const OPT_READER_ROLES = 'zmi_service_mailbox_reader_roles';    // roles permitted to read a shared service mailbox
	const OPT_FLAGS        = 'zmi_flags';                           // switches, all off until an administrator turns one on

	/** Normalized identity for a user. Always the full shape, even when unset. */
	public static function identity( int $uid ): array {
		$raw = ( $uid > 0 ) ? get_user_meta( $uid, self::META_IDENTITY, true ) : '';
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'upn'     => ZDZ_Mailbox_Identity::normalize( (string) ( $raw['upn'] ?? '' ) ),
			'oid'     => (string) ( $raw['oid'] ?? '' ),
			'aliases' => ZDZ_Mailbox_Identity::clean_list( (array) ( $raw['aliases'] ?? array() ) ),
		);
	}

	/**
	 * Write a user's identity, validated + collision-guarded.
	 *
	 * @param int    $uid
	 * @param string $upn
	 * @param array  $aliases raw address list
	 * @param array  $extra   optional { oid }
	 * @return true|WP_Error  WP_Error names the colliding owner (never a silent overwrite).
	 */
	public static function save_identity( int $uid, string $upn, array $aliases, array $extra = array() ) {
		if ( $uid <= 0 ) {
			return new WP_Error( 'zmi_uid', 'Invalid user.' );
		}
		$upn = ZDZ_Mailbox_Identity::normalize( $upn );
		if ( '' !== $upn && ! is_email( $upn ) ) {
			return new WP_Error( 'zmi_upn', 'Primary mailbox is not a valid email address.' );
		}
		$aliases = ZDZ_Mailbox_Identity::clean_list( $aliases, $upn );

		foreach ( $aliases as $addr ) {
			if ( ! is_email( $addr ) ) {
				return new WP_Error( 'zmi_alias', sprintf( 'Not saved: "%s" is not an email address.', $addr ) );
			}
		}

		// Every proposed address must not already belong to another account or a service box.
		foreach ( array_merge( '' !== $upn ? array( $upn ) : array(), $aliases ) as $addr ) {
			$guard = self::collision( $addr, $uid );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}
		}

		$cur = self::identity( $uid );
		$val = array(
			'upn'     => $upn,
			'oid'     => (string) ( $extra['oid'] ?? $cur['oid'] ),
			'aliases' => $aliases,
		);
		update_user_meta( $uid, self::META_IDENTITY, $val );
		self::write_through( $uid, $val );
		ZDZ_Mailbox_Identity::flush_index();
		return true;
	}

	/**
	 * Keep `zsch_mailbox` in step with the identity: the address the Scheduler's settings page offers for this person. Left
	 * blank, there is none but the account's own.
	 *
	 * NOTHING HERE WRITES `zdz_login_aliases`. Those are the addresses somebody signs in with. An address that reaches a
	 * mailbox is not a way into an account, and one that becomes the primary mailbox does not stop being one. They are set
	 * on the profile, under "Backup sign-in addresses", by whoever may (ZDZ_Signin_Routes::save_addresses()).
	 */
	private static function write_through( int $uid, array $identity ): void {
		$upn = ZDZ_Mailbox_Identity::normalize( (string) ( $identity['upn'] ?? '' ) );
		if ( '' === $upn ) {
			delete_user_meta( $uid, 'zsch_mailbox' );
		} elseif ( is_email( $upn ) ) {
			update_user_meta( $uid, 'zsch_mailbox', $upn );
		}
	}

	/**
	 * Does $addr belong to anyone but $self_uid (another person, or a shared mailbox)? A WP_Error that says whose it is,
	 * else true.
	 */
	public static function collision( string $addr, int $self_uid ) {
		$addr = ZDZ_Mailbox_Identity::normalize( $addr );
		if ( '' === $addr ) {
			return true;
		}
		if ( ZDZ_Mailbox_Identity::is_service_address( $addr ) ) {
			return new WP_Error( 'zmi_collide_service', sprintf( '%s is registered as a shared/service mailbox; it cannot also be a personal alias.', $addr ) );
		}
		// Exact WP account email belonging to someone else.
		$owner = get_user_by( 'email', $addr );
		if ( $owner instanceof WP_User && (int) $owner->ID !== $self_uid ) {
			return new WP_Error( 'zmi_collide_user', sprintf( '%s is already the account email of %s.', $addr, $owner->display_name ) );
		}
		// One of someone else's other addresses; or this account's own email, and a colleague's profile names it as theirs.
		$other = ZDZ_Mailbox_Identity::user_for_address( $addr );
		$other = $other > 0 && $other !== $self_uid ? $other : ZDZ_Mailbox_Identity::claimed_by( $addr );
		if ( $other > 0 && $other !== $self_uid ) {
			$u = get_userdata( $other );
			return new WP_Error( 'zmi_collide_alias', sprintf( '%s is already assigned to %s.', $addr, $u ? $u->display_name : ( 'user #' . $other ) ) );
		}
		return true;
	}

	/**
	 * Give an account its first identity from what the site already knows: its calendar mailbox and its backup sign-in
	 * addresses, else its email. An account that has an identity is left alone, so this may run on every profile view.
	 */
	public static function seed_from_settings( int $uid ): void {
		if ( $uid <= 0 ) {
			return;
		}
		$existing = get_user_meta( $uid, self::META_IDENTITY, true );
		if ( is_array( $existing ) && ! empty( $existing ) ) {
			return;
		}
		$upn     = ZDZ_Mailbox_Identity::mailbox_for_user( $uid );
		$aliases = ZDZ_Mailbox_Identity::aliases_for_user( $uid );
		$whose   = '' !== $upn ? get_user_by( 'email', $upn ) : false;
		if ( $whose instanceof WP_User && (int) $whose->ID !== $uid ) {
			$upn = ''; // a colleague's own account email is not taken for this person's
		}
		// Not checked for other collisions: this is what the site already uses.
		$val = array( 'upn' => $upn, 'oid' => '', 'aliases' => $aliases );
		update_user_meta( $uid, self::META_IDENTITY, $val );
		self::write_through( $uid, $val );
		ZDZ_Mailbox_Identity::flush_index();
	}

	// ── shared mailboxes ────────────────────────────────────────────

	/** @return array<int,array{address:string}> */
	public static function service_mailboxes(): array {
		return self::clean_services( (array) get_option( self::OPT_SERVICE, array() ) );
	}

	public static function set_service_mailboxes( array $rows ): void {
		update_option( self::OPT_SERVICE, self::clean_services( $rows ) );
		ZDZ_Mailbox_Identity::flush_index();
	}

	/** Valid addresses only, each once. */
	private static function clean_services( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$addr = ZDZ_Mailbox_Identity::normalize( (string) ( is_array( $r ) ? ( $r['address'] ?? '' ) : '' ) );
			if ( '' !== $addr && is_email( $addr ) ) {
				$out[ $addr ] = array( 'address' => $addr );
			}
		}
		return array_values( $out );
	}

	// ── settings ────────────────────────────────────────────────────

	/** The business's own domains: this app's setting, else the Business Profile's app domain, else none. */
	public static function internal_domains(): array {
		$raw = (string) get_option( self::OPT_DOMAINS, '' );
		$out = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( $raw ) ) as $d ) {
			$d = trim( $d );
			if ( '' !== $d ) {
				$out[] = $d;
			}
		}
		if ( ! empty( $out ) ) {
			return $out;
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'get' ) ) {
			$domain = strtolower( trim( (string) ZDZ_Business_Profile::get( 'web.app_domain', '' ) ) );
			if ( '' !== $domain ) {
				return array( $domain );
			}
		}
		return array();
	}

	/** The roles that may read a shared mailbox in the Inbox. Administrators only, until someone chooses more. */
	public static function service_mailbox_reader_roles(): array {
		$roles = get_option( self::OPT_READER_ROLES, array( 'administrator' ) );
		return array_values( array_filter( array_map( 'strval', (array) $roles ) ) ) ?: array( 'administrator' );
	}

	public static function flag( string $key, bool $default = false ): bool {
		$flags = (array) get_option( self::OPT_FLAGS, array() );
		return isset( $flags[ $key ] ) ? ( 'yes' === $flags[ $key ] ) : $default;
	}

	public static function set_flag( string $key, bool $on ): void {
		$flags         = (array) get_option( self::OPT_FLAGS, array() );
		$flags[ $key ] = $on ? 'yes' : 'no';
		update_option( self::OPT_FLAGS, $flags );
	}
}
