<?php
/**
 * Theme-level data permissions - cross-plugin access control.
 *
 * What a person may see and do with the business's data, from the most specific answer:
 *   1. the person's own setting (user meta zdz_data_permissions, on their profile screen);
 *   2. the business's setting for their role (org.yml roles[].data_permissions, option
 *      zdz_role_data_permissions, or the filter of that name);
 *   3. the platform's default for the role (ROLE_DEFAULTS).
 * A role nobody described gets nothing, and the shared device's role is never widened.
 *
 * All plugins consume this via:
 *   ZDZ_Data_Permissions::can( $user_id, 'view_company_revenue' )
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ZDZ_Data_Permissions {

	private static $instance = null;

	/** @var array Static request cache - prevents redundant DB queries during a single request. */
	private static $resolved_cache = [];

	/** What the business set per role: [ role => [ permission => 'allow'|'deny' ] ]. */
	const OPT_ROLES = 'zdz_role_data_permissions';

	/**
	 * The platform's defaults per role. Read them through role_defaults(), which puts the business's own over them.
	 */
	const ROLE_DEFAULTS = [
		'zdz_owner' => [
			'view_company_revenue'      => 'allow',
			'view_others_data'          => 'allow',
			'view_own_commission'       => 'allow',
			'view_others_commissions'   => 'allow',
			'run_commission_calculation' => 'allow',
			'edit_cogs_catalog'         => 'allow',
			'view_commission_audit_trail'=> 'allow',
			'access_web_research'       => 'allow',
			'access_deep_research'      => 'allow',
			'upload_to_knowledge_vault' => 'allow',
			'lead_crew'                 => 'allow',
			'handoff_jobs'              => 'allow',
			'view_team_projects'        => 'allow',
		],
		'zdz_admin' => [
			'view_company_revenue'      => 'allow',
			'view_others_data'          => 'allow',
			'view_own_commission'       => 'allow',
			'view_others_commissions'   => 'allow',
			'run_commission_calculation' => 'allow',
			'edit_cogs_catalog'         => 'allow',
			'view_commission_audit_trail'=> 'allow',
			'access_web_research'       => 'allow',
			'access_deep_research'      => 'allow',
			'upload_to_knowledge_vault' => 'allow',
			'lead_crew'                 => 'allow',
			'handoff_jobs'              => 'allow',
			'view_team_projects'        => 'allow',
		],
		'zdz_sales' => [
			'view_company_revenue'      => 'deny',
			'view_others_data'          => 'deny',
			'view_own_commission'       => 'allow',
			'view_others_commissions'   => 'deny',
			'run_commission_calculation' => 'allow',
			'edit_cogs_catalog'         => 'deny',
			'view_commission_audit_trail'=> 'deny',
			'access_web_research'       => 'allow',
			'access_deep_research'      => 'deny',
			'upload_to_knowledge_vault' => 'deny',
			// Whoever closes the sale may hand a job component to a specialist.
			'lead_crew'                 => 'deny',
			'handoff_jobs'              => 'allow',
			'view_team_projects'        => 'allow',  // every Project's basic info (no amounts); switch off per person
		],
		'zdz_operator' => [
			'view_company_revenue'      => 'deny',
			'view_others_data'          => 'allow',
			'view_own_commission'       => 'deny',
			'view_others_commissions'   => 'deny',
			'run_commission_calculation' => 'allow',
			'edit_cogs_catalog'         => 'deny',
			'view_commission_audit_trail'=> 'allow',
			'access_web_research'       => 'deny',
			'access_deep_research'      => 'deny',
			'upload_to_knowledge_vault' => 'deny',
			// Coordinating work includes leading a crew and handing off.
			'lead_crew'                 => 'allow',
			'handoff_jobs'              => 'allow',
			'view_team_projects'        => 'deny',
		],
		'zdz_mfg' => [
			'view_company_revenue'      => 'deny',
			'view_others_data'          => 'deny',
			'view_own_commission'       => 'deny',
			'view_others_commissions'   => 'deny',
			'run_commission_calculation' => 'deny',
			'edit_cogs_catalog'         => 'deny',
			'view_commission_audit_trail'=> 'deny',
			'access_web_research'       => 'deny',
			'access_deep_research'      => 'deny',
			'upload_to_knowledge_vault' => 'deny',
			// The production lead leads a crew.
			'lead_crew'                 => 'allow',
			'handoff_jobs'              => 'deny',
			'view_team_projects'        => 'deny',
		],
		'zdz_tech' => [
			'view_company_revenue'      => 'deny',
			'view_others_data'          => 'allow',
			'view_own_commission'       => 'deny',
			'view_others_commissions'   => 'deny',
			'run_commission_calculation' => 'deny',
			'edit_cogs_catalog'         => 'deny',
			'view_commission_audit_trail'=> 'deny',
			'access_web_research'       => 'allow',
			'access_deep_research'      => 'allow',
			'upload_to_knowledge_vault' => 'allow',
			'lead_crew'                 => 'deny',
			'handoff_jobs'              => 'deny',
			'view_team_projects'        => 'deny',
		],
		// -- zdz_general, the shared device: ALL-DENY ------------------------
		// The assistant, the home figures (class-zdz-kpi-metrics.php) and the
		// chat's tier for a shared device all read this row, so least privilege
		// is decided in one place.
		'zdz_general' => [
			'view_company_revenue'       => 'deny',
			'view_others_data'           => 'deny',
			'view_own_commission'        => 'deny',
			'view_others_commissions'    => 'deny',
			'run_commission_calculation' => 'deny',
			'edit_cogs_catalog'          => 'deny',
			'view_commission_audit_trail'=> 'deny',
			'access_web_research'        => 'deny',
			'access_deep_research'       => 'deny',
			'upload_to_knowledge_vault'  => 'deny',
			'lead_crew'                  => 'deny',  // a kiosk is never a lead
			'handoff_jobs'               => 'deny',
			'view_team_projects'        => 'deny',
		],
	];

	/** All known permission keys. Used for validation. */
	const ALL_KEYS = [
		'view_company_revenue',
		'view_others_data',
		'view_own_commission',
		'view_others_commissions',
		'run_commission_calculation',
		'edit_cogs_catalog',
		'view_commission_audit_trail',
		'access_web_research',
		'access_deep_research',
		'upload_to_knowledge_vault',
		'lead_crew',
		'handoff_jobs',
		'view_team_projects',
	];

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// No hooks needed - this is a static utility class.
	}

	/**
	 * Check whether a user has a specific data permission.
	 *
	 * @param int    $user_id    WordPress user ID.
	 * @param string $permission One of self::ALL_KEYS.
	 * @return bool True if allowed, false if denied.
	 */
	public static function can( int $user_id, string $permission ): bool {
		$resolved = self::resolve( $user_id );
		return ( $resolved[ $permission ] ?? 'deny' ) === 'allow';
	}

	/**
	 * Resolve all data permissions for a user.
	 *
	 * Resolution order:
	 *   1. Per-user override (zdz_data_permissions meta) - if 'allow' or 'deny'
	 *   2. The role's defaults (role_defaults()) - if meta is 'default' or missing
	 *   3. Hard deny - if the role is not one of the platform's
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string, string> Map of permission key => 'allow'|'deny'.
	 */
	public static function resolve( int $user_id ): array {
		// Request-level cache
		if ( isset( self::$resolved_cache[ $user_id ] ) ) {
			return self::$resolved_cache[ $user_id ];
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return self::all_deny();
		}

		// The first of the person's roles the platform knows. A subscriber, a
		// WooCommerce customer or an account whose role is not registered at the
		// moment has none, and starts from all-deny: a permissive default would
		// hand them other people's data without anybody deciding it.
		$role = null;
		foreach ( $user->roles as $r ) {
			if ( isset( self::ROLE_DEFAULTS[ $r ] ) || 'administrator' === $r ) {
				$role = $r;
				break;
			}
		}

		// The shared device gets the shared-device profile whichever role carries the platform's trait
		// (ZDZ_User_Roles::is_shared_device), never the profile of the role it happens to hold.
		if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' )
			&& ZDZ_User_Roles::is_shared_device( (int) $user_id ) && isset( self::ROLE_DEFAULTS[ ZDZ_User_Roles::SHARED_DEVICE_ROLE ] ) ) {
			$role = ZDZ_User_Roles::SHARED_DEVICE_ROLE;
		}

		// An unknown role starts from all-deny; the person's own setting below can still grant.
		$role_defaults = self::role_defaults( (string) $role );

		// Fetch per-user overrides
		$overrides = get_user_meta( $user_id, 'zdz_data_permissions', true );
		if ( ! is_array( $overrides ) ) {
			$overrides = [];
		}

		$resolved = [];
		foreach ( self::ALL_KEYS as $key ) {
			$user_val = $overrides[ $key ] ?? 'default';
			if ( in_array( $user_val, [ 'allow', 'deny' ], true ) ) {
				$resolved[ $key ] = $user_val;
			} else {
				$resolved[ $key ] = $role_defaults[ $key ] ?? 'deny';
			}
		}

		// Cache for this request lifecycle
		self::$resolved_cache[ $user_id ] = $resolved;
		return $resolved;
	}

	/**
	 * What a role may do before anybody's own setting: the platform's default with the business's own over it. All-deny
	 * for a role the platform does not know. The shared device's row is a floor: a business cannot widen it.
	 *
	 * @return array<string,string> permission => 'allow' | 'deny', every key of ALL_KEYS
	 */
	public static function role_defaults( string $role ): array {
		$base = self::ROLE_DEFAULTS[ 'administrator' === $role ? 'zdz_admin' : $role ] ?? null;
		if ( null === $base ) {
			return self::all_deny();
		}
		$base += self::all_deny();
		if ( 'zdz_general' === $role ) {
			return $base;
		}
		$set = apply_filters( 'zdz_role_data_permissions', (array) get_option( self::OPT_ROLES, [] ) );
		foreach ( (array) ( is_array( $set ) ? ( $set[ $role ] ?? [] ) : [] ) as $key => $val ) {
			if ( isset( $base[ $key ] ) && in_array( $val, [ 'allow', 'deny' ], true ) ) {
				$base[ $key ] = $val;
			}
		}
		return $base;
	}

	/**
	 * Get a human-readable permissions summary for admin UI and audit logging.
	 */
	public static function get_summary( int $user_id ): array {
		$resolved  = self::resolve( $user_id );
		$overrides = get_user_meta( $user_id, 'zdz_data_permissions', true );
		if ( ! is_array( $overrides ) ) {
			$overrides = [];
		}

		$summary = [];
		foreach ( self::ALL_KEYS as $key ) {
			$summary[ $key ] = [
				'effective' => $resolved[ $key ],
				'source'    => isset( $overrides[ $key ] ) && in_array( $overrides[ $key ], [ 'allow', 'deny' ], true )
					? 'override'
					: 'role_default',
			];
		}
		return $summary;
	}

	/**
	 * Build a permission context block for AI prompt injection.
	 */
	public static function build_prompt_block( int $user_id ): string {
		$resolved = self::resolve( $user_id );
		$user     = get_userdata( $user_id );
		$role     = $user ? ( $user->roles[0] ?? 'unknown' ) : 'unknown';

		$block  = "\n=== DATA PERMISSIONS ===\n";
		$block .= "User: " . ( $user ? $user->display_name : 'Unknown' ) . " ({$role})\n";
		$block .= "Resolved permissions:\n";

		$labels = [
			'view_company_revenue'      => 'Company revenue figures',
			'view_others_data'          => 'Other employees\' data',
			'view_own_commission'       => 'Own commission details',
			'view_others_commissions'   => 'Others\' commission details',
			'run_commission_calculation' => 'Run commission calculations',
			'edit_cogs_catalog'         => 'Edit COGS catalog',
			'view_commission_audit_trail'=> 'Commission audit trail',
			'access_web_research'       => 'Web research queries',
			'access_deep_research'      => 'Deep research queries',
			'upload_to_knowledge_vault' => 'Knowledge Vault uploads',
			'lead_crew'                 => 'Lead a crew (assign & oversee)',
			'handoff_jobs'              => 'Hand off job components',
			'view_team_projects'        => 'Every Project\'s basic info (no amounts)',
		];

		foreach ( $resolved as $key => $val ) {
			$label = $labels[ $key ] ?? $key;
			$icon  = $val === 'allow' ? '[y]' : '[x]';
			$block .= "  {$icon} {$label}\n";
		}

		return $block;
	}

	/** Return all-deny permissions (for invalid/guest users). */
	private static function all_deny(): array {
		return array_fill_keys( self::ALL_KEYS, 'deny' );
	}

	/**
	 * Clear the request-level resolve cache. Call after writing a user's
	 * zdz_data_permissions meta within the same request so a subsequent can()
	 * sees the new value (otherwise the first resolve of that uid is cached).
	 *
	 * @param int|null $user_id Clear one user, or all when null.
	 */
	public static function flush_cache( $user_id = null ): void {
		if ( null === $user_id ) {
			self::$resolved_cache = [];
		} else {
			unset( self::$resolved_cache[ (int) $user_id ] );
		}
	}
}
