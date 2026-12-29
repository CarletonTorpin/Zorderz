<?php
/**
 * ZLES_Pages — who has a lessons page, and its address.
 *
 * One address a person, in their user meta (META), set only by an administrator (ZLES_Admin). It is checked when it is
 * saved and again every time it is read, so a value written some other way is never shown or opened: https, on one of the
 * sites a lessons page may be on, with no user name, password or port in it.
 *
 * THE SITES are this one, the domains in the Business Profile (each with and without "www."), and any others an
 * administrator lists on the settings page (HOSTS_OPTION), or an Identity Pack does:
 *
 *   # rules.yml
 *   lessons:
 *     allowed_hosts: [videos.example.com]
 *
 * The filter `zles_allowed_hosts` has the last word.
 *
 * @package Zorderz\Lessons
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZLES_Pages {

	const META         = 'zles_page_url';
	const HOSTS_OPTION = 'zles_hosts';
	const MAX_HOSTS    = 20;
	const MAX_URL      = 500;

	/** The staff roles. Never the shared-device role. */
	const ROLES = array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' );

	/* ── the sites a page may be on ───────────────────────────────────────────────────────────── */

	/** A host name in lower case ("videos.example.com"), or '' when it is not one. An https address gives its host. */
	public static function clean_host( $raw ): string {
		$h = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
		if ( 0 === strpos( $h, 'https://' ) ) {
			$h = (string) wp_parse_url( $h, PHP_URL_HOST );
		}
		return strlen( $h ) <= 253 && preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/', $h ) ? $h : '';
	}

	/** The business's own: this site, and the domains in the Business Profile, each with and without "www.". */
	public static function own_hosts(): array {
		$own = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$own[] = ZDZ_Business_Profile::get( 'web.app_domain', '' );
			$own[] = ZDZ_Business_Profile::get( 'web.marketing_domain', '' );
		}
		$out = array();
		foreach ( $own as $h ) {
			$h = self::clean_host( $h );
			if ( '' !== $h ) {
				$bare                  = 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
				$out[ $bare ]          = true;
				$out[ 'www.' . $bare ] = true;
			}
		}
		return array_keys( $out );
	}

	/** The others, as an administrator listed them. */
	public static function more_hosts(): array {
		$h = get_option( self::HOSTS_OPTION, array() );
		return self::host_list( is_array( $h ) ? $h : array() )['ok'];
	}

	/** Every site a lessons page may be on. */
	public static function hosts(): array {
		$h = apply_filters( 'zles_allowed_hosts', array_values( array_unique( array_merge( self::own_hosts(), self::more_hosts() ) ) ) );
		return array_values( array_unique( array_filter( array_map( array( __CLASS__, 'clean_host' ), is_array( $h ) ? $h : array() ) ) ) );
	}

	/** A list as someone gave it: { ok: the hosts, once each and at most MAX_HOSTS; refused: what is not one }. */
	public static function host_list( array $list ): array {
		$out = array( 'ok' => array(), 'refused' => array() );
		foreach ( $list as $raw ) {
			$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
			$h   = self::clean_host( $raw );
			if ( '' === $h ) {
				if ( '' !== $raw ) {
					$out['refused'][] = $raw;
				}
			} elseif ( ! in_array( $h, $out['ok'], true ) ) {
				if ( count( $out['ok'] ) < self::MAX_HOSTS ) {
					$out['ok'][] = $h;
				} else {
					$out['refused'][] = $raw;
				}
			}
		}
		return $out;
	}

	/* ── an address ───────────────────────────────────────────────────────────────────────────── */

	/** The address when a lessons page may have it, else ''. A page's password is typed on the page, never carried in a link. */
	public static function clean_url( $raw ): string {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $raw || strlen( $raw ) > self::MAX_URL || preg_match( '/[\s\x00-\x1f\x7f<>"\'`\\\\]/', $raw ) ) {
			return '';
		}
		$p = wp_parse_url( $raw );
		if ( ! is_array( $p ) || 'https' !== strtolower( $p['scheme'] ?? '' ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['port'] ) ) {
			return '';
		}
		return in_array( strtolower( $p['host'] ?? '' ), self::hosts(), true ) ? $raw : '';
	}

	/* ── who ──────────────────────────────────────────────────────────────────────────────────── */

	public static function is_shared_device( int $uid ): bool {
		if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) ) {
			return true;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) ) {
			return (bool) ZDZ_Hierarchy::is_kiosk( $uid );
		}
		$u = get_userdata( $uid );
		return $u && in_array( 'zdz_general', (array) $u->roles, true );
	}

	/** An account in Privacy View; when the check itself fails, yes. */
	public static function is_privacy_view( int $uid ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** An account that never has Lessons, whatever is saved for it. */
	public static function excluded( int $uid ): bool {
		return $uid <= 0 || self::is_shared_device( $uid ) || self::is_privacy_view( $uid );
	}

	/** Owners and administrators: they see which pages are set. */
	public static function is_admin( int $uid ): bool {
		if ( self::excluded( $uid ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_admin' ) ) {
			return (bool) ZDZ_Hierarchy::is_admin( $uid );
		}
		return user_can( $uid, 'manage_options' );
	}

	/** This person's own page, or ''. */
	public static function url_for( int $uid ): string {
		return self::excluded( $uid ) ? '' : self::clean_url( get_user_meta( $uid, self::META, true ) );
	}

	/** May this person open Lessons? Someone with a page of their own, and the admin tier. */
	public static function may_open( int $uid ): bool {
		return '' !== self::url_for( $uid ) || self::is_admin( $uid );
	}

	/** Every page that is set, for the admin tier: [ { name, url } ] by name. */
	public static function all_set(): array {
		$out = array();
		foreach ( self::with_a_page() as $u ) {
			$url = self::url_for( (int) $u->ID );
			if ( '' !== $url ) {
				$out[] = array( 'name' => (string) $u->display_name, 'url' => $url );
			}
		}
		usort( $out, function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
		return $out;
	}

	/** The accounts with anything saved for them. */
	private static function with_a_page(): array {
		return array_filter( (array) get_users( array( 'meta_key' => self::META, 'fields' => array( 'ID', 'display_name' ), 'number' => 500 ) ), 'is_object' ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one read of a key only a few accounts have, for an administrator
	}

	/** The people a page can be set for, by name: id => name. Staff, and anyone who has one already. */
	public static function people(): array {
		$out = array();
		$everybody = array_filter( array_merge( (array) get_users( array( 'role__in' => self::ROLES, 'fields' => array( 'ID', 'display_name' ), 'number' => 500 ) ), self::with_a_page() ), 'is_object' );
		if ( function_exists( 'zdz_people_ready' ) ) {
			zdz_people_ready( $everybody );
		}
		foreach ( $everybody as $u ) {
			if ( ! self::excluded( (int) $u->ID ) ) {
				$out[ (int) $u->ID ] = (string) $u->display_name;
			}
		}
		natcasesort( $out );
		return $out;
	}

	/* ── an Identity Pack ─────────────────────────────────────────────────────────────────────── */

	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['lessons'] = ZDZ_Identity_Pack::option_consumer( __( 'Lessons', 'zorderz' ), 'rules', array( 'lessons.allowed_hosts' ), array( __CLASS__, 'plan_hosts' ) );
		}
		return $consumers;
	}

	/** rules.yml `lessons.allowed_hosts`: the other sites a page may be on, in place of the ones listed now. */
	public static function plan_hosts( array $data ): array {
		$path = 'lessons.allowed_hosts';
		$plan = ZDZ_Identity_Pack::plan();
		$list = self::host_list( is_array( $data[ $path ] ) ? $data[ $path ] : array( $data[ $path ] ) );
		foreach ( $list['refused'] as $raw ) {
			/* translators: %s: what was written */
			$plan['refused'][] = array( 'path' => $path, 'why' => sprintf( __( '"%s" is not a site\'s name (videos.example.com).', 'zorderz' ), $raw ) );
		}
		if ( $list['ok'] ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, self::HOSTS_OPTION, $list['ok'] );
		}
		return $plan;
	}
}
