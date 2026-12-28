<?php
/**
 * Zorderz: stored names that changed
 *
 * When a release renames something Zorderz stores (an option, a user meta key,
 * a role, a capability, a table, a cron hook, an app's id), this service carries
 * what the site has under the earlier name over to the current one, so nothing
 * is lost on an update. A fresh install has nothing to carry.
 *
 * WHY ONE SERVICE
 * A stored name that changes and is not carried fails without a word. A setting
 * goes back to its default, a person's app disappears from their home. A role is
 * the worst: WordPress keeps only the roles that are registered now, so the
 * person is left with none, and every check that reads a role slug stops
 * matching, the shared-device check among them. The steps below are ordered so
 * that this cannot happen.
 *
 * DESIGN
 *  - Idempotent. Guarded by a stored version; running it again only carries what
 *    is not there yet and never overwrites a value under the current name.
 *  - Non-destructive by default. Options and user meta are COPIED, not moved, so
 *    a rollback is possible until cleanup is explicitly run.
 *  - Reported. Every step writes what it did, and what it left alone, to the report.
 *  - Additive-then-subtractive for roles. New roles are registered and users
 *    reassigned BEFORE any old role is removed, so nobody is ever role-less.
 *  - Declared by the app that owns the name, as a row on the `zdz_rename_map`
 *    filter, never as a migration of its own.
 *
 * USAGE
 *   Automatic, once per VERSION, while the theme loads.
 *   Dry run: define( 'ZDZ_RENAME_DRY_RUN', true ) in wp-config.php.
 *   Report:  get_option( 'zdz_rename_migration_report' )
 *   Drop the copies kept under earlier names: wp eval 'ZDZ_Rename_Migration::cleanup();'
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Rename_Migration {

	/** Raised in a release that adds a row to the map, so that a site which ran the last one carries the new names too. */
	const VERSION = 3;

	const VERSION_OPTION = 'zdz_rename_migration_version';
	const REPORT_OPTION  = 'zdz_rename_migration_report';
	const LOCK_OPTION    = 'zdz_rename_migration_lock';
	const LOCK_S         = 600;

	/** @var array Lines collected for the report. */
	private static $log = [];

	/**
	 * Every rename there is: earlier name => current name, by kind.
	 *
	 * @return array{tables:array,options:array,user_meta:array,roles:array,caps:array,cron:array,app_ids:array,app_id_meta:array}
	 */
	public static function map() {
		// An app or an add-on declares the names it renames on the `zdz_rename_map` filter, in this same shape.
		$map = [
			'tables'      => [], // table names without $wpdb->prefix
			'options'     => [], // exact option keys
			'user_meta'   => [], // exact user meta keys
			'roles'       => [], // role slugs
			'caps'        => [], // capabilities
			'cron'        => [], // cron hooks
			/*
			 * App-id VALUES stored inside meta arrays. Renaming a meta KEY is not enough: zdz_allowed_apps /
			 * zdz_denied_apps / zdz_home_pins hold app ids as values. Without the value rename, a grant keeps
			 * pointing at an id nothing registers and the person's tile silently disappears.
			 */
			'app_ids'     => [],
			// Meta keys whose value is a list of app ids.
			'app_id_meta' => [ 'zdz_allowed_apps', 'zdz_denied_apps', 'zdz_home_pins' ],
		];

		/**
		 * The rows of every app: the same structure, with the app's own keys merged in.
		 */
		return apply_filters( 'zdz_rename_map', $map );
	}

	/** Should we write, or only report what we would do? */
	private static function dry_run() {
		return defined( 'ZDZ_RENAME_DRY_RUN' ) && ZDZ_RENAME_DRY_RUN;
	}

	private static function log( $line ) {
		self::$log[] = $line;
	}

	/**
	 * Entry point. Idempotent and lock-guarded.
	 */
	public static function maybe_run() {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		if ( ! self::lock() ) {
			return; // another request is at it
		}

		self::$log = [];
		self::log( sprintf( 'Zorderz stored names v%d starting%s', self::VERSION, self::dry_run() ? ' (DRY RUN)' : '' ) );

		$map = self::map();

		self::migrate_tables( $map['tables'] );
		self::migrate_options( $map['options'] );
		self::migrate_user_meta( $map['user_meta'] );
		self::migrate_roles_and_caps( $map['roles'], $map['caps'] );
		self::migrate_cron( $map['cron'] );
		self::migrate_app_id_values( $map['app_ids'] ?? [], $map['app_id_meta'] ?? [] );

		self::log( 'Complete.' );

		update_option( self::REPORT_OPTION, self::$log, false );
		if ( ! self::dry_run() ) {
			update_option( self::VERSION_OPTION, self::VERSION, false );
		}
		delete_option( self::LOCK_OPTION );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( "[Zorderz rename] \n" . implode( "\n", self::$log ) );
		}
	}

	/**
	 * One request at a time. A request that the host stopped in the middle leaves its lock behind: after LOCK_S it counts
	 * for nothing, else the names would never be carried over, and nobody would be told.
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION, 0 );
		if ( abs( time() - $held ) < self::LOCK_S ) {
			return false;
		}
		update_option( self::LOCK_OPTION, time(), false );
		return true;
	}

	/**
	 * Tables are renamed in place. Destructive, so we verify the target does not
	 * already exist and that the source does.
	 */
	private static function migrate_tables( array $tables ) {
		global $wpdb;
		foreach ( $tables as $old => $new ) {
			$old_t = $wpdb->prefix . $old;
			$new_t = $wpdb->prefix . $new;

			$has_old = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_t ) ) === $old_t;
			$has_new = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_t ) ) === $new_t;

			if ( ! $has_old ) {
				self::log( "table  SKIP  {$old_t} (source absent)" );
				continue;
			}

			if ( $has_new ) {
				// Both tables exist. This happens on a real upgrade: WordPress
				// loads plugins BEFORE the theme, so a plugin's own schema code
				// can create the new-named table before this migration runs.
				// Skipping it would leave the rows where nothing reads them, so
				// when the new table is empty and the old one has data, the data
				// is copied across.
				$old_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$old_t}`" ); // phpcs:ignore WordPress.DB.PreparedSQL
				$new_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new_t}`" ); // phpcs:ignore WordPress.DB.PreparedSQL

				if ( 0 === $old_rows ) {
					self::log( "table  SKIP  {$old_t} -> {$new_t} (target exists; source empty)" );
					continue;
				}
				if ( $new_rows > 0 ) {
					self::log( "table  MANUAL {$old_t} ({$old_rows} rows) -> {$new_t} ({$new_rows} rows) : BOTH have data, not merged automatically" );
					continue;
				}
				if ( self::dry_run() ) {
					self::log( "table  WOULD  copy {$old_rows} rows {$old_t} -> {$new_t}" );
					continue;
				}
				// Copy only the columns the two tables share, so a schema that
				// gained or lost a column between versions still transfers.
				$old_cols = self::column_names( $old_t );
				$new_cols = self::column_names( $new_t );
				$shared   = array_values( array_intersect( $old_cols, $new_cols ) );
				if ( ! $shared ) {
					self::log( "table  FAIL  {$old_t} -> {$new_t} (no shared columns)" );
					continue;
				}
				$list = '`' . implode( '`,`', $shared ) . '`';
				$wpdb->query( "INSERT INTO `{$new_t}` ({$list}) SELECT {$list} FROM `{$old_t}`" ); // phpcs:ignore WordPress.DB.PreparedSQL
				$moved = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new_t}`" ); // phpcs:ignore WordPress.DB.PreparedSQL
				self::log( sprintf(
					'table  %s  copied %d/%d rows %s -> %s (%d shared cols; source retained)',
					$moved === $old_rows ? 'OK   ' : 'WARN ',
					$moved, $old_rows, $old_t, $new_t, count( $shared )
				) );
				continue;
			}
			if ( self::dry_run() ) {
				self::log( "table  WOULD  {$old_t} -> {$new_t}" );
				continue;
			}
			// Table identifiers cannot be bound; they are drawn from our own
			// constant map and prefixed by $wpdb, never from user input.
			$wpdb->query( "RENAME TABLE `{$old_t}` TO `{$new_t}`" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_t ) ) === $new_t;
			self::log( ( $ok ? 'table  OK    ' : 'table  FAIL  ' ) . "{$old_t} -> {$new_t}" );
		}
	}

	/**
	 * Column names for a table, on MySQL or SQLite.
	 *
	 * @param string $table Fully-prefixed table name.
	 * @return string[]
	 */
	private static function column_names( $table ) {
		global $wpdb;
		$rows = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = [];
		foreach ( (array) $rows as $r ) {
			if ( isset( $r['Field'] ) ) {
				$out[] = $r['Field'];
			}
		}
		return $out;
	}

	/**
	 * Options are COPIED. The old key is left in place so a rollback is possible;
	 * cleanup() removes them once the install is known good.
	 */
	private static function migrate_options( array $options ) {
		foreach ( $options as $old => $new ) {
			$val = get_option( $old, null );
			if ( null === $val ) {
				continue;
			}
			if ( null !== get_option( $new, null ) ) {
				self::log( "option SKIP  {$old} -> {$new} (target set)" );
				continue;
			}
			if ( self::dry_run() ) {
				self::log( "option WOULD  {$old} -> {$new}" );
				continue;
			}
			update_option( $new, $val, false );
			self::log( "option OK    {$old} -> {$new} (original retained)" );
		}
	}

	/**
	 * User meta is COPIED for every user that holds the old key.
	 */
	private static function migrate_user_meta( array $meta ) {
		global $wpdb;
		foreach ( $meta as $old => $new ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", $old )
			);
			if ( ! $rows ) {
				continue;
			}
			$n = 0;
			foreach ( $rows as $row ) {
				$existing = get_user_meta( $row->user_id, $new, true );
				if ( '' !== $existing && null !== $existing && [] !== $existing ) {
					continue;
				}
				if ( ! self::dry_run() ) {
					update_user_meta( $row->user_id, $new, wp_slash( maybe_unserialize( $row->meta_value ) ) ); // (it takes slashes off what it is given)
				}
				$n++;
			}
			self::log( sprintf( 'meta   %s %s -> %s (%d user%s)', self::dry_run() ? 'WOULD ' : 'OK   ', $old, $new, $n, 1 === $n ? '' : 's' ) );
		}
	}

	/**
	 * Roles are additive first. Every user is moved onto the new role before any
	 * old role is removed, so no account is ever left without one.
	 *
	 * The order matters. With the old role removed first, WordPress would filter
	 * it out of every account that holds it, and an account without a role gets
	 * whatever a check does for "no role".
	 */
	private static function migrate_roles_and_caps( array $roles, array $caps ) {
		$wp_roles = wp_roles();

		// First the new roles, each with the old one's definition.
		foreach ( $roles as $old => $new ) {
			if ( $wp_roles->is_role( $new ) ) {
				self::log( "role   SKIP  {$new} (exists)" );
				continue;
			}
			$old_role = $wp_roles->get_role( $old );
			if ( ! $old_role ) {
				self::log( "role   SKIP  {$old} (absent)" );
				continue;
			}
			$label = isset( $wp_roles->role_names[ $old ] ) ? $wp_roles->role_names[ $old ] : $new;
			$caps_in = (array) $old_role->capabilities;

			// Carry renamed capabilities across at the same time.
			foreach ( $caps as $cap_old => $cap_new ) {
				if ( ! empty( $caps_in[ $cap_old ] ) ) {
					$caps_in[ $cap_new ] = true;
				}
			}
			if ( ! self::dry_run() ) {
				add_role( $new, $label, $caps_in );
			}
			self::log( sprintf( 'role   %s %s -> %s (%d caps)', self::dry_run() ? 'WOULD ' : 'OK   ', $old, $new, count( $caps_in ) ) );
		}

		// Then every user moves onto the new role.
		foreach ( $roles as $old => $new ) {
			$users = get_users( [ 'role' => $old, 'fields' => 'ID' ] );
			foreach ( $users as $uid ) {
				if ( ! self::dry_run() ) {
					$u = new WP_User( $uid );
					$u->add_role( $new );
					$u->remove_role( $old );
				}
			}
			if ( $users ) {
				self::log( sprintf( 'users  %s %s -> %s (%d)', self::dry_run() ? 'WOULD ' : 'OK   ', $old, $new, count( $users ) ) );
			}
		}

		// Capabilities a user was given directly rather than by a role.
		foreach ( $caps as $cap_old => $cap_new ) {
			$holders = get_users( [ 'meta_key' => $GLOBALS['wpdb']->get_blog_prefix() . 'capabilities', 'fields' => 'ID' ] );
			$moved = 0;
			foreach ( $holders as $uid ) {
				$u = new WP_User( $uid );
				if ( isset( $u->allcaps[ $cap_old ] ) && ! isset( $u->allcaps[ $cap_new ] ) ) {
					if ( ! self::dry_run() ) {
						$u->add_cap( $cap_new );
					}
					$moved++;
				}
			}
			if ( $moved ) {
				self::log( sprintf( 'cap    %s %s -> %s (%d users)', self::dry_run() ? 'WOULD ' : 'OK   ', $cap_old, $cap_new, $moved ) );
			}
		}

		// Last, the old roles go, but ONLY once nobody holds them.
		foreach ( $roles as $old => $new ) {
			if ( ! $wp_roles->is_role( $old ) ) {
				continue;
			}
			$remaining = get_users( [ 'role' => $old, 'fields' => 'ID', 'number' => 1 ] );
			if ( $remaining ) {
				self::log( "role   KEEP  {$old} (still held, not removed)" );
				continue;
			}
			if ( ! self::dry_run() ) {
				remove_role( $old );
			}
			self::log( sprintf( 'role   %s removed %s', self::dry_run() ? 'WOULD ' : 'OK   ', $old ) );
		}
	}

	/**
	 * Rewrite app-id VALUES held inside per-user grant lists.
	 *
	 * Runs after the meta keys have been copied, so it operates on the new keys.
	 * Idempotent: an id already renamed is left alone.
	 */
	private static function migrate_app_id_values( array $ids, array $keys ) {
		if ( ! $ids || ! $keys ) {
			return;
		}
		global $wpdb;
		foreach ( $keys as $key ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", $key )
			);
			$touched = 0;
			foreach ( (array) $rows as $row ) {
				$list = maybe_unserialize( $row->meta_value );
				if ( ! is_array( $list ) ) {
					continue;
				}
				$new = [];
				foreach ( $list as $app ) {
					$new[] = $ids[ $app ] ?? $app;
				}
				$new = array_values( array_unique( $new ) );
				if ( $new === $list ) {
					continue;
				}
				if ( ! self::dry_run() ) {
					update_user_meta( $row->user_id, $key, $new );
				}
				$touched++;
			}
			if ( $touched ) {
				self::log( sprintf( 'appid  %s %s (%d user%s)', self::dry_run() ? 'WOULD ' : 'OK   ', $key, $touched, 1 === $touched ? '' : 's' ) );
			}
		}
	}

	/** A scheduled job goes on under its current hook at the time, and in the rhythm, it already has. */
	private static function migrate_cron( array $cron ) {
		foreach ( $cron as $old => $new ) {
			$ts = wp_next_scheduled( $old );
			if ( ! $ts ) {
				continue;
			}
			if ( ! self::dry_run() ) {
				$rhythm = (string) wp_get_schedule( $old );
				wp_clear_scheduled_hook( $old );
				if ( ! wp_next_scheduled( $new ) ) {
					if ( '' === $rhythm ) {
						wp_schedule_single_event( $ts, $new );
					} else {
						wp_schedule_event( $ts, $rhythm, $new );
					}
				}
			}
			self::log( sprintf( 'cron   %s %s -> %s', self::dry_run() ? 'WOULD ' : 'OK   ', $old, $new ) );
		}
	}

	/**
	 * Delete the options and user meta kept under their earlier names.
	 *
	 * Nothing calls it. An administrator runs it by hand (see USAGE) once the
	 * site is known to work under the current names.
	 */
	public static function cleanup() {
		$map = self::map();
		foreach ( $map['options'] as $old => $new ) {
			if ( null !== get_option( $new, null ) ) {
				delete_option( $old );
			}
		}
		global $wpdb;
		foreach ( $map['user_meta'] as $old => $new ) {
			$wpdb->delete( $wpdb->usermeta, [ 'meta_key' => $old ] );
		}
		return true;
	}
}
