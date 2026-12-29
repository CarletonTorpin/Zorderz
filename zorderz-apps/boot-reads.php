<?php
/**
 * What the apps read on every request, read once.
 *
 * Each app asks while it loads whether its tables are of its version and whether its switches are on. Those are options
 * WordPress does not load by itself, so every one was a statement of its own, on every page, poll, and scheduled run.
 *
 *   ZDZ_Boot_Reads::together()  fetches them in one statement, before the first app loads. An option that is not on the
 *                               list is simply read when it is asked for.
 *   zdz_people_ready()          reads a list of people together before a loop asks about each of them.
 *   zdz_tables_seen()           remembers that an app's tables were found, instead of looking for each of them every time.
 *
 * @package Zorderz\Apps
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZDZ_Boot_Reads' ) ) {
	class ZDZ_Boot_Reads {

		/**
		 * Options read on every request, whoever asks for what. A name belongs here when the code that runs while the site loads
		 * asks for it; one that is only read by a screen does not.
		 */
		const OPTIONS = array(
			'zana_db_version', 'zana_ledger_db', 'zana_more_db_version', 'zana_referrals_db', 'zana_umem_enabled',
			'zana_umem_weekly', 'zaw_db_version', 'zcc_db_version', 'zch_db_version', 'zdz_apps_autoinstall_done',
			'zdz_apps_version', 'zdz_core_cred_state', 'zdz_debug_capture', 'zdz_llm_ledger_db', 'zdz_places_rekeyed',
			'zdz_privacy_view_declared', 'zdz_project_est_floor', 'zdz_rename_migration_version', 'zdz_role_labels',
			'zdz_salt_fingerprints', 'zdz_staging_pin', 'zdz_team_files_state', 'zest_crm_lead', 'zest_desk_mode',
			'zest_desk_since', 'zest_outside_watch', 'zest_outside_watch_table', 'zhr_db_version', 'zic_db_version',
			'zic_rewrite_flushed', 'zim_needs_reseed', 'zjob_geo_restamp_done', 'zjob_project_signal_db_version',
			'zkv_names_done', 'zml_3d_gate_url', 'zprep_db_version', 'zprep_jobs_schema_version', 'zprep_remakes_schema',
			'zrcpt_options', 'zro_db_version', 'zrp_settings', 'zsm_enabled', 'zsm_schema_ver', 'zstock_db_version',
			'zsv_db_version', 'zter_db_version',
			'WPLANG',
		);

		/** The same for the short-lived notes (transients) read on every request. */
		const TRANSIENTS = array( 'zkv_schema_ok', 'zkv_flush_rewrite', 'zsch_version_beacon', 'zsch_tzdata_look', 'zib_active_logged' );

		/** Where the look is remembered: app => { v: the version it was made at, at: when }. Loaded by WordPress itself. */
		const SEEN = 'zdz_apps_seen_schema';

		/** How long a look counts, in seconds. */
		const SEEN_FOR = 3600;

		/**
		 * Are this app's tables (and the columns it needs) there? $look goes and sees; its yes counts for an hour and for this
		 * version only, its no is never remembered. A page of wp-admin always looks, so a table somebody removed by hand is
		 * noticed as soon as an administrator comes by.
		 *
		 * @param string   $app     The app's own word, such as 'jobs'.
		 * @param string   $version The version its tables should be of.
		 * @param callable $look    Answers true when everything is there.
		 */
		public static function tables_seen( string $app, string $version, callable $look ): bool {
			$all  = get_option( self::SEEN, array() );
			$all  = is_array( $all ) ? $all : array();
			$row  = is_array( $all[ $app ] ?? null ) ? $all[ $app ] : array();
			$age  = time() - (int) ( $row['at'] ?? 0 );
			$good = (string) ( $row['v'] ?? '' ) === $version && $age >= 0 && $age < self::SEEN_FOR;
			$page = function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
			if ( $good && ! $page ) {
				return true;
			}
			$there = (bool) $look();
			if ( $there === $good ) {
				return $there;   // nothing new to remember
			}
			if ( $there ) {
				$all[ $app ] = array( 'v' => $version, 'at' => time() );
			} else {
				unset( $all[ $app ] );
			}
			update_option( self::SEEN, $all, true );
			return $there;
		}

		/** Fetch them. Reading only. */
		public static function together(): void {
			if ( ! function_exists( 'wp_prime_option_caches' ) || ( function_exists( 'wp_installing' ) && wp_installing() ) ) {
				return;
			}
			$names = self::OPTIONS;
			if ( ! wp_using_ext_object_cache() ) { // else a transient is not an option
				foreach ( self::TRANSIENTS as $t ) {
					$names[] = '_transient_' . $t;
					$names[] = '_transient_timeout_' . $t;
				}
			}
			wp_prime_option_caches( $names );
		}
	}
}

if ( ! function_exists( 'zdz_people_ready' ) ) {
	/**
	 * A list of people (ids, or rows with an ID) that is about to be gone through one by one: which role, which initials, may
	 * they open this. Each of them would be two statements of their own; this reads them together, in two.
	 */
	function zdz_people_ready( $users ): void {
		$ids = array();
		foreach ( (array) $users as $u ) {
			$ids[] = (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
		}
		if ( count( $ids ) > 1 && function_exists( 'cache_users' ) ) {
			cache_users( $ids );
		}
	}
}

if ( ! function_exists( 'zdz_tables_seen' ) ) {
	/** ZDZ_Boot_Reads::tables_seen(), under a name an app can ask for before it relies on it. */
	function zdz_tables_seen( string $app, string $version, callable $look ): bool {
		return ZDZ_Boot_Reads::tables_seen( $app, $version, $look );
	}
}
