<?php
/**
 * Custom Roles and Capabilities
 *
 * Zorderz ships a default role shape suited to a small operating business. A
 * business renames the roles (its Identity Pack's org.yml `roles[].label`) and
 * adjusts what each may do; the slugs are the platform's own and are the same on
 * every install.
 *
 *   OWNER     (zdz_owner)    — Full access: all apps, all data, analytics.
 *   ADMIN     (zdz_admin)    — Full access, plus platform administration.
 *   SALES     (zdz_sales)    — Sells work: estimates, leads, own commission.
 *   OPERATOR  (zdz_operator) — Coordinates work: estimates, surveys, follow-up.
 *   MFG       (zdz_mfg)      — Production lead: job queue, supply requests.
 *   TECH      (zdz_tech)     — Field staff: field-only tools.
 *   GENERAL   (zdz_general)  — Shared device. Least privilege by design.
 *
 * The shared-device check is is_shared_device(): a capability first, the slug as
 * well, so a new label never switches it off. Other checks match a slug as a
 * literal string: change labels freely, and a slug only through
 * ZDZ_Rename_Migration, which moves the people who hold it.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_User_Roles {

	/**
	 * Role definitions: slug => [label, capabilities, default_apps].
	 * default_apps = null means "all apps" (admin/owner bypass).
	 */
	private static $role_defs = [
		'zdz_owner' => [
			'label' => 'Owner',
			'caps'  => [], // Gets admin caps dynamically
			'apps'  => null, // All apps
		],
		'zdz_admin' => [
			'label' => 'Administrator',
			'caps'  => [], // Gets admin caps dynamically
			'apps'  => null, // All apps
		],
		'zdz_sales' => [
			'label' => 'Salesperson',
			'caps'  => [ 'read' => true ],
			'apps'  => [ 'estimate-creator', 'sales-analytics', 'leads', 'commission-calculator', 'zdz-notes' ],
		],
		'zdz_operator' => [
			'label' => 'Operator',
			'caps'  => [ 'read' => true ],
			'apps'  => [ 'estimate-creator', 'surveys', 'zdz-notes' ],
		],
		'zdz_mfg' => [
			'label' => 'Production Lead',
			'caps'  => [ 'read' => true ],
			'apps'  => [ 'estimate-creator', 'zdz-notes' ],
		],
		'zdz_tech' => [
			'label' => 'Field Staff',
			'caps'  => [ 'read' => true ],
			'apps'  => [ 'zdz-notes' ],
		],
		// ── zdz_general, the shared device ──────────────────────────────────
		// The account of a device everybody uses, such as a shared tablet. It is
		// the MOST-shared identity on the platform, so it carries the FEWEST
		// privileges: the chat, the camera, the receipts, and the team's messages to
		// read (the messaging app enforces read-only for this role itself). Nothing
		// that makes a record or shows a figure: no estimates, leads, commission or
		// surveys.
		//                          role at its own capability layer)
		'zdz_general' => [
			'label' => 'General (Shared Kiosk)',
			'caps'  => [ 'read' => true ],
			'apps'  => [ 'sales-analytics', 'zdz-camera', 'receipts', 'internal-messaging' ],
		],
	];

	/**
	 * Human-readable role labels (used by View-As, admin dashboard, etc.)
	 */
	public static function get_role_labels(): array {
		// The business names its roles (org.yml roles[].label); the slugs stay the platform's.
		$overrides = (array) get_option( 'zdz_role_labels', [] );
		$labels = [
			'administrator' => 'WP Administrator',
			'zdz_owner'      => 'Owner',
			'zdz_admin'      => 'Administrator',
			'zdz_sales'      => 'Salesperson',
			'zdz_operator'   => 'Operator',
			'zdz_mfg'        => 'Production Lead',
			'zdz_tech'       => 'Field Staff',
			'zdz_general'    => 'General (Shared Kiosk)',
			'subscriber'    => 'Subscriber',
		];
		return array_merge( $labels, array_intersect_key( $overrides, $labels ) );
	}

	/**
	 * Get the default allowed apps for a given role.
	 * Returns null for "all apps" (owner/admin), or an array of app IDs.
	 */
	public static function get_default_apps_for_role( string $role ) {
		// A pack may set which apps a role gets by default — the app mix is a
		// property of the business, not of the platform. `true` means every app;
		// it is spelled out rather than reusing null, so that "not configured" and
		// "configured to everything" can never be the same stored value.
		$granted = (array) get_option( 'zdz_role_default_apps', [] );
		if ( array_key_exists( $role, $granted ) ) {
			if ( true === $granted[ $role ] ) {
				return null;
			}
			if ( is_array( $granted[ $role ] ) ) {
				return $granted[ $role ];
			}
		}
		if ( isset( self::$role_defs[ $role ] ) ) {
			return self::$role_defs[ $role ]['apps'];
		}
		// WP administrator also gets all apps
		if ( 'administrator' === $role ) {
			return null;
		}
		return [];
	}

	/**
	 * Check if a role is an admin-level role (all apps by default).
	 */
	public static function is_admin_role( string $role ): bool {
		return in_array( $role, [ 'administrator', 'zdz_owner', 'zdz_admin' ], true );
	}

	/**
	 * The platform's shared-device role. One of the two things is_shared_device()
	 * reads; never the sole security test.
	 */
	const SHARED_DEVICE_ROLE = 'zdz_general';

	/**
	 * The capability that marks a shared device. Granted on the shared-device role
	 * at activation, so the check holds whatever the business calls the role.
	 */
	const SHARED_DEVICE_CAP = 'zdz_is_shared_device';

	/** User meta: the role a person had when it was taken away and no other was given (follow_role()). */
	const ROLE_BEFORE = 'zdz_role_before';

	/**
	 * Is this user a shared device?
	 *
	 * The capability is the primary signal; the platform's shared-device role slug
	 * is read as well. The shared-device profile is the most restrictive one there
	 * is, so every consumer takes `true` as the MORE restrictive path. A caller
	 * without this class falls back to the slug.
	 *
	 * @param int $uid
	 * @return bool
	 */
	public static function is_shared_device( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		$user = get_userdata( $uid );
		// Primary signal: the capability/trait (survives a role relabel). On a network, WordPress answers yes to every
		// capability for a network administrator, this one too: for them only what their own roles hold counts.
		$network_admin = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_super_admin' ) && is_super_admin( $uid );
		if ( $network_admin ? ( $user && ! empty( $user->allcaps[ self::SHARED_DEVICE_CAP ] ) ) : user_can( $uid, self::SHARED_DEVICE_CAP ) ) {
			return true;
		}
		// The role slug counts too.
		if ( $user && in_array( self::SHARED_DEVICE_ROLE, (array) $user->roles, true ) ) {
			return true;
		}
		return false;
	}

	public static function init() {
		add_action( 'user_register', [ __CLASS__, 'set_default_apps' ] );
		add_action( 'set_user_role', [ __CLASS__, 'follow_role' ], 10, 3 );
		add_action( 'init', [ __CLASS__, 'name_wp_roles' ], 1 );
		add_filter( 'editable_roles', [ __CLASS__, 'tell_apart' ] );
	}

	/**
	 * WordPress' own screens (Users, Add New User) show a role under the name it was first stored with. For this
	 * request they show the platform's roles under the names the business uses. Nothing is written.
	 */
	public static function name_wp_roles(): void {
		if ( ! function_exists( 'wp_roles' ) ) {
			return;
		}
		$wp     = wp_roles();
		$labels = self::get_role_labels();
		foreach ( array_keys( self::$role_defs ) as $slug ) {
			if ( isset( $wp->roles[ $slug ], $wp->role_names[ $slug ] ) ) {
				$wp->roles[ $slug ]['name'] = $labels[ $slug ];
				$wp->role_names[ $slug ]    = $labels[ $slug ];
			}
		}
	}

	/**
	 * The roles to choose from when a person is added or changed on WordPress's own forms. Two of one name cannot be told
	 * apart, so WordPress's administrator is then called as in User Management ("WP Administrator").
	 */
	public static function tell_apart( $roles ) {
		if ( is_array( $roles ) && isset( $roles['administrator']['name'], $roles['zdz_admin']['name'] ) && $roles['administrator']['name'] === $roles['zdz_admin']['name'] ) {
			$roles['administrator']['name'] = self::get_role_labels()['administrator'];
		}
		return $roles;
	}

	/**
	 * Create/update custom roles on theme activation.
	 */
	public static function activate() {
		$admin_caps = get_role( 'administrator' ) ? get_role( 'administrator' )->capabilities : [];

		foreach ( self::$role_defs as $slug => $def ) {
			$caps = ! empty( $def['caps'] ) ? $def['caps'] : $admin_caps;

			// Update capabilities IN PLACE. Never remove_role() then add_role()
			// on a live site: WordPress filters each user's roles against the
			// currently registered set, so between the two calls every holder of
			// this role is role-less, and any permission check running in that
			// window falls through to a default. Activation can fire on any
			// request, so that window is real.
			$existing = get_role( $slug );
			if ( $existing ) {
				foreach ( array_keys( (array) $existing->capabilities ) as $cap ) {
					if ( ! isset( $caps[ $cap ] ) ) {
						$existing->remove_cap( $cap );
					}
				}
				foreach ( $caps as $cap => $grant ) {
					if ( $grant ) {
						$existing->add_cap( $cap );
					}
				}
			} else {
				add_role( $slug, $def['label'], $caps );
			}
		}

		// Add the zdz_access_app capability to all custom roles
		foreach ( array_keys( self::$role_defs ) as $slug ) {
			$role = get_role( $slug );
			if ( $role ) {
				$role->add_cap( 'zdz_access_app' );
			}
		}

		// The shared-device capability goes on the shared-device role at every activation
		// (as zdz_access_app does above), so the loop that brings a role's capabilities
		// in line can never strip it for good.
		$shared = get_role( self::SHARED_DEVICE_ROLE );
		if ( $shared ) {
			$shared->add_cap( self::SHARED_DEVICE_CAP );
		}
	}

	/**
	 * Remove custom roles on theme deactivation.
	 */
	public static function deactivate() {
		foreach ( array_keys( self::$role_defs ) as $slug ) {
			remove_role( $slug );
		}
	}

	/**
	 * A person who gets another role gets that role's starting apps in place of the old one's. An app they were given
	 * beyond those of the old role stays; an app they were denied stays denied. A new account has no list yet: that is
	 * set_default_apps(). A role taken away and none given ('') changes nothing: nobody without a role sees an app. It is
	 * remembered, so that the next role they get takes its apps away.
	 *
	 * @param int      $user_id
	 * @param string   $role      The new role.
	 * @param string[] $old_roles
	 */
	public static function follow_role( $user_id, $role, $old_roles = [] ) {
		$old = (string) ( array_values( (array) $old_roles )[0] ?? '' );
		if ( '' === (string) $role ) {
			if ( '' !== $old ) {
				update_user_meta( (int) $user_id, self::ROLE_BEFORE, $old );
			}
			return;
		}
		if ( '' === $old ) {
			$old = (string) get_user_meta( (int) $user_id, self::ROLE_BEFORE, true );
		}
		delete_user_meta( (int) $user_id, self::ROLE_BEFORE );
		$list = get_user_meta( (int) $user_id, 'zdz_allowed_apps', true );
		if ( '' === $old || $old === $role || ! is_array( $list ) ) {
			return;
		}
		$was = self::get_default_apps_for_role( $old );
		$now = self::get_default_apps_for_role( (string) $role );
		if ( null === $now ) {
			self::set_default_apps( (int) $user_id ); // every app
			return;
		}
		$own = null === $was ? [] : array_diff( $list, $was ); // whoever held every app by role was given none by hand
		update_user_meta( (int) $user_id, 'zdz_allowed_apps', array_values( array_unique( array_merge( $now, $own ) ) ) );
		do_action( 'zdz_person_apps_set', (int) $user_id );
	}

	/**
	 * Assign default apps when a new user is registered.
	 */
	public static function set_default_apps( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$role = $user->roles[0] ?? 'subscriber';
		$apps = self::get_default_apps_for_role( $role );

		// null = "all apps" — fetch all app IDs
		if ( null === $apps && class_exists( 'ZDZ_Plugin_API' ) ) {
			$all_apps = ZDZ_Plugin_API::get_instance()->get_all_apps();
			$apps = array_keys( $all_apps );
		}

		if ( ! is_array( $apps ) ) {
			$apps = [];
		}

		update_user_meta( $user_id, 'zdz_allowed_apps', $apps );
		// An app that everybody on the team has gives itself here, as it does when the person signs in.
		do_action( 'zdz_person_apps_set', (int) $user_id );
	}
}

ZDZ_User_Roles::init();
