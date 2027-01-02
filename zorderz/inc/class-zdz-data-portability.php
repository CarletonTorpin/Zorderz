<?php
/**
 * ZDZ_Data_Portability - Company Data Export / Import (Tools -> Zorderz Data).
 *
 * One place where a business owner takes ALL of their Zorderz company data off one install and restores it on another
 * (a fresh WordPress + Zorderz). It is the portability / backup / migration tool, and the honest record of what moved: a
 * count for every app, on the way out and on the way in.
 *
 * WHAT GOES
 *   Each app says it for itself (apps/<app>/company-data.php, read by ZDZ_Company_Data): everything under an app's names
 *   goes, unless its list names it and says why it stays. table_rule() and option_rule() are the two questions, and the
 *   export, the import and the page ask the same ones. A key is held back three times over: by its name, by the list, and
 *   by its VALUE (a value locked with this site's own key, or a copy of one of this site's keys pasted anywhere).
 *
 * THE FILE
 *   zorderz-data-<site>-<time>.zip
 *     zorderz-data.json        the head, a manifest of counts, settings, accounts, media records, posts and terms
 *     tables/<table>.jsonl     one row a line, written and read a page at a time, so a long table never sits in memory
 *     uploads/...              the media library's files, and every other file in uploads that a row points to
 *     files/<app>/<folder>/... the files of a folder an app keeps for itself
 *   Without PHP's zip extension the file is one .json with the rows inside and no files. Files made by earlier versions
 *   (rows inside zorderz-data.json) are read as well.
 *
 * DESIGN
 *   - GO THROUGH WORDPRESS, NOT RAW SQL. Options are read already unserialized and written with update_option (WordPress
 *     re-serializes), so the serialized-data corruption that breaks naive find-and-replace never happens. Rows move as
 *     plain associative arrays.
 *   - PRESERVE PRIMARY KEYS on import into an EMPTY install. Because the target is fresh, re-inserting rows with their
 *     original ids keeps every intra-Zorderz foreign key (estimate to line, item to scheme, row to user) valid with no
 *     remapping. Users are restored with their original ids too, which keeps those references valid; the fresh install's
 *     default admin may be replaced by the imported owner (documented, and a dry run is offered first).
 *   - NOTHING IS LOST SILENTLY. Rows of a table the target does not have, rows that came without their key, and values
 *     that were refused are each counted and shown.
 *   - AN ADDRESS OF THE OLD SITE'S FILES BECOMES THE NEW SITE'S on the way in, in rows and settings alike.
 *
 * SCOPE: import assumes a FRESH target (empty Zorderz tables). Re-import is idempotent (REPLACE by primary key). Merging
 * into a populated install is out of scope and would need id remapping.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zdz-company-data.php';

class ZDZ_Data_Portability {

	/** The shape of the file. 1: every row inside zorderz-data.json. 2: rows in tables/<table>.jsonl. Both are read. */
	const FORMAT_VERSION = 2;

	/** Rows read from a table at a time. */
	const PAGE = 500;

	/** Rows written in one statement. */
	const BATCH = 100;

	/** What stands where a copy of one of this site's keys stood in somebody's words. */
	const KEY_WORDS = '[a key was here]';

	/** Capability required to export or import. */
	const CAP = 'manage_options';

	/** Admin page slug (under Tools). */
	const SLUG = 'zdz-data-portability';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_post_zdz_data_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_zdz_data_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_zdz_load_sample', array( __CLASS__, 'handle_load_sample' ) );
	}

	/* ---------------------------------------------------------------------- */
	/* Configuration (all filterable)                                          */
	/* ---------------------------------------------------------------------- */

	/** Do these words begin with one of the prefixes? */
	private static function begins( string $name, array $prefixes ): bool {
		foreach ( $prefixes as $p ) {
			if ( is_string( $p ) && '' !== $p && 0 === strpos( $name, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/** Beginnings of every area's names (ZDZ_Company_Data), hidden ones ("_zest_") included. */
	private static function area_prefixes(): array {
		$out = array();
		foreach ( ZDZ_Company_Data::areas() as $list ) {
			foreach ( $list['names'] as $n ) {
				$out[] = $n;
				$out[] = '_' . ltrim( $n, '_' );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Bare-name prefixes (after $wpdb->prefix) that identify a Zorderz table even when no list claims it. */
	private static function table_prefixes(): array {
		return (array) apply_filters( 'zdz_export_table_prefixes', array(
			'zdz_', 'zana_', 'zstock_', 'zg_', 'zcc_', 'zkv_', 'zjob_', 'zim_',
			'zic_', 'zsch_', 'zest_', 'zsv_', 'zl_', 'zlg_', 'zprep_', 'zsketch_',
		) );
	}

	/** Option-name prefixes that identify a Zorderz option even when no list claims it. */
	private static function option_prefixes(): array {
		return (array) apply_filters( 'zdz_export_option_prefixes', array(
			'zdz_', 'zana_', 'zstock_', 'zg_', 'zcc_', 'zkv_', 'zjob_', 'zim_',
			'zic_', 'zsch_', 'zest_', 'zsv_', 'zorderz_',
		) );
	}

	/**
	 * Portable WordPress-core settings that SHOULD travel with the business (so a
	 * fresh install lands with the right identity and behaviour, not WP defaults):
	 * site title, tagline, timezone, date/time/week, and the permalink structure.
	 * Deliberately EXCLUDES install-specific options (siteurl, home, upload paths):
	 * carrying those would point the new site at the old one and break it. The import
	 * only applies names on this list, so the uploaded file cannot smuggle others in.
	 */
	private static function portable_wp_settings(): array {
		return (array) apply_filters( 'zdz_export_wp_settings', array(
			'blogname', 'blogdescription', 'timezone_string', 'gmt_offset',
			'date_format', 'time_format', 'start_of_week', 'permalink_structure',
			'WPLANG', 'blog_charset',
		) );
	}

	/**
	 * Name prefixes that identify a Zorderz-owned custom post type or taxonomy.
	 * These live in WordPress' shared posts/terms tables (not our zXX_ tables), so
	 * they are discovered by object name via get_post_types()/get_taxonomies() and
	 * matched here - e.g. zrcpt_receipt (Receipts), zdz_bug_report, zdz_item_subtype.
	 */
	private static function object_prefixes(): array {
		return (array) apply_filters( 'zdz_export_object_prefixes', array(
			'zdz_', 'zrcpt_', 'zana_', 'zest_', 'zkv_', 'zim_', 'zsch_',
			'zstock_', 'zcc_', 'zic_', 'zg_', 'zl_', 'zsv_', 'zjob_', 'zprep_', 'zorderz_',
		) );
	}

	private static function is_zorderz_object( string $name ): bool {
		return '' !== ZDZ_Company_Data::area_of( $name ) || self::begins( $name, self::object_prefixes() );
	}

	/** Does a post type of Zorderz' go, and if not, why: [ go, area, kind, why ]. Asked on the way out and on the way in. */
	public static function post_rule( string $type ): array {
		$r = ZDZ_Company_Data::rule( 'posts', $type );
		if ( $r['said'] && ! $r['go'] ) {
			return array( 'go' => false, 'area' => $r['area'], 'kind' => $r['kind'], 'why' => $r['why'] );
		}
		return array( 'go' => self::is_zorderz_object( $type ), 'area' => $r['area'], 'kind' => '', 'why' => '' );
	}

	/** True if the option name is one of Zorderz' (mirrors the export discovery rule). */
	private static function is_zorderz_option( string $name ): bool {
		return '' !== ZDZ_Company_Data::area_of( $name ) || self::begins( $name, self::option_prefixes() );
	}

	/**
	 * Case-insensitive substrings that mark an option name as a secret. Anything
	 * matching is NEVER exported, unless an app's list names that one setting among
	 * the ones that go. A table's column has a rule of its own (is_secret_column()).
	 */
	private static function secret_markers(): array {
		return (array) apply_filters( 'zdz_export_secret_markers', array(
			'api_key', 'apikey', 'client_secret', 'client_id', 'access_token',
			'refresh_token', 'oauth', '_secret', 'secret_', 'password', '_pass',
			'private_key', 'private_pem', 'vapid_private', 'webhook_secret', 'signing', 'bearer',
		) );
	}

	/**
	 * Name ENDINGS that mark a secret. Checked as suffixes (not substrings) so that
	 * 'token_count' or 'monkey' never match, but 'zdz_core_review_bridge_key' and
	 * 'zsch_graph_token' do. For a credential whose option
	 * name carries no obvious marker word.
	 */
	private static function secret_suffixes(): array {
		return (array) apply_filters( 'zdz_export_secret_suffixes', array(
			'_key', '_token', '_secret', '_pass', '_password', '_pem',
		) );
	}

	/**
	 * Authoritative EXACT option names known to hold secrets, self-declaring per module.
	 * A new credential option is excluded the moment it is added to its owning module's
	 * list. Core's list is the single source of truth in ZDZ_Core_Settings::secret_fields();
	 * other modules add theirs via the filter. Exclusion by declaration comes first; the guesses at names are the
	 * net under it.
	 */
	private static function secret_option_names(): array {
		$names = array();
		if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'secret_fields' ) ) {
			foreach ( (array) ZDZ_Core_Settings::secret_fields() as $f ) {
				$names[] = 'zdz_core_' . $f;
			}
		}
		$names = array_merge( $names, array(
			'zsch_graph_token',   // Microsoft Graph OAuth bundle (access/refresh token nested in value)
			'zsch_google_token',  // Google OAuth bundle, if connected
			'zkv_poe_api_key',    // Knowledge-vault Poe key (also encrypted at rest)
			'zic_fb_oauth',       // FreshBooks OAuth store, if present
			'zim_vapid_private_pem', // Team (messaging) Web Push signing key
		) );
		$names = (array) apply_filters( 'zdz_export_secret_option_names', $names );
		return array_map( 'strtolower', array_values( array_unique( array_filter( $names ) ) ) );
	}

	/**
	 * Nested array KEYS that mark a secret leaf inside an option value, redacted wherever
	 * they appear at any depth. Catches a credential nested in a value even when the option
	 * NAME is not obviously a secret (e.g. an OAuth token bundle stored under one option).
	 */
	private static function secret_value_keys(): array {
		return (array) apply_filters( 'zdz_export_secret_value_keys', array(
			'access_token', 'refresh_token', 'client_secret', 'api_key', 'apikey',
			'private_key', 'private_pem', 'webhook_secret', 'bearer', 'oauth_token', 'password',
			'client_id', 'secret',
		) );
	}

	/**
	 * Table name endings to skip when no list says anything of the table: queues, caches that are
	 * made again, and stores of sign-ins. A whole name works as an ending too. Each app names its
	 * own tables that stay in its company-data.php; this is the net under them.
	 */
	private static function skip_table_suffixes(): array {
		return (array) apply_filters( 'zdz_export_skip_table_suffixes', array(
			'_parse_jobs', '_turn_jobs', '_step_jobs', '_sync', '_notification_queue', '_push_subscriptions',
			'calendar_accounts', '_cache', '_transients',
		) );
	}

	/** User meta keys to skip whatever the lists say: roles travel on their own and are given again through WordPress. */
	private static function skip_user_meta(): array {
		global $wpdb;
		return array(
			'session_tokens',
			'zdz_kiosk_demo', // a live kiosk switch (and its PIN hash) belongs to one install's session
			$wpdb->prefix . 'capabilities',
			$wpdb->prefix . 'user_level',
		);
	}

	/* ---------------------------------------------------------------------- */
	/* Discovery                                                               */
	/* ---------------------------------------------------------------------- */

	/**
	 * Settings that say who gets in, or who may let others in. A file sets them on a new site; on one with a setting of its own,
	 * or with more than one account, the site's own word stands: the accounts of another site are other people.
	 */
	const DOORS = array( 'zdz_signin_managers', 'zdz_signin_issuer', 'zdz_second_way_in' );

	/** Is this setting decided here already, or is somebody else here? The accounts in a file come after its settings. */
	private static function runs_already( string $name ): bool {
		return null !== get_option( $name, null ) || count( get_users( array( 'number' => 2, 'fields' => 'ID' ) ) ) > 1;
	}

	/**
	 * Option names that describe THIS install's state rather than the business, and so never
	 * travel in either direction: schema/version markers (importing one would tell a fresh
	 * install that migrations it never ran are done, or re-run ones it did), migration
	 * bookkeeping, diagnostic switches (debug capture writes a log into wp-content), and the
	 * Web Push keypair (each install must sign with its own key).
	 */
	public static function is_non_portable_option( string $name ): bool {
		$patterns = (array) apply_filters( 'zdz_export_non_portable_option_patterns', array(
			'/_db_version$/',
			'/_schema$/',          // per-table schema markers (zdz_media_schema, zdz_notifications_schema, ...)
			'/_rewrite_flushed$/', // one-time rewrite flush flags
			'/^zdz_(apps|item_engine|audit_log)_version$/',
			'/^zdz_rename_migration_/',
			'/^zdz_migrated_/',
			'/_migrated$/',
			'/^zdz_debug_/',
			'/_privacy_view_(?:mode|tests)$/', // what an app opens to an account in Privacy View: decided on each site
			'/^zdz_apps_autoinstall/',
			'/^zim_vapid_/',
		) );
		foreach ( $patterns as $re ) {
			if ( is_string( $re ) && '' !== $re && @preg_match( $re, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when a bare table name (without $wpdb->prefix) may be written by an import: it must
	 * be one of Zorderz' and must not be one that stays. This is the same rule the export uses
	 * to choose tables, applied on the way back in, so a crafted bundle cannot REPLACE rows
	 * into WordPress core tables (options, users, usermeta, posts, ...).
	 */
	public static function is_importable_table( string $bare ): bool {
		return self::table_rule( $bare )['go'];
	}

	/**
	 * Does a table (its name without $wpdb->prefix) go, and if not, why: [ go, area, kind, why ].
	 *
	 * @return array{go:bool,area:string,kind:string,why:string}
	 */
	public static function table_rule( string $bare ): array {
		$out = array( 'go' => false, 'area' => '', 'kind' => '', 'why' => '' );
		if ( '' === $bare || preg_match( '/[^A-Za-z0-9_]/', $bare ) ) {
			return $out;
		}
		$r           = ZDZ_Company_Data::rule( 'tables', $bare );
		$out['area'] = $r['area'];
		if ( $r['said'] && ! $r['go'] ) {
			return array_intersect_key( $r, $out );
		}
		if ( ! $r['said'] ) {
			if ( '' === $r['area'] && ! self::begins( $bare, self::table_prefixes() ) ) {
				return $out;
			}
			foreach ( self::skip_table_suffixes() as $sfx ) {
				if ( is_string( $sfx ) && '' !== $sfx && substr( $bare, -strlen( $sfx ) ) === $sfx ) {
					$out['kind'] = 'state';
					return $out;
				}
			}
		}
		$out['go'] = true;
		return $out;
	}

	/**
	 * Does a stored setting go, and if not, why: [ go, area, kind, why ]. In this order: what its app's list says; a
	 * credential's row (never, whatever a list says); a name that looks like a key; a name that looks like this install's
	 * own state. The last two give way to a list that names this very setting among the ones that go.
	 *
	 * @return array{go:bool,area:string,kind:string,why:string}
	 */
	public static function option_rule( string $name ): array {
		$r   = ZDZ_Company_Data::rule( 'settings', $name );
		$out = array( 'go' => false, 'area' => $r['area'], 'kind' => '', 'why' => '' );
		if ( ! self::is_zorderz_option( $name ) ) {
			return $out;
		}
		if ( $r['said'] && ! $r['go'] ) {
			return array_intersect_key( $r, $out );
		}
		$named = $r['said'] && ZDZ_Company_Data::named( $name );
		if ( in_array( strtolower( $name ), self::secret_option_names(), true ) || ( ! $named && self::is_secret( $name ) ) ) {
			$out['kind'] = 'key';
			return $out;
		}
		if ( ! $named && self::is_non_portable_option( $name ) ) {
			$out['kind'] = 'state';
			return $out;
		}
		$out['go'] = true;
		return $out;
	}

	/**
	 * Does something kept on a person ('people') or on a post or a file ('records') go? WordPress' own and other
	 * plugins' go too, as long as their name is not a key's.
	 *
	 * @return array{go:bool,area:string,kind:string,why:string}
	 */
	public static function meta_rule( string $part, string $name ): array {
		$r   = ZDZ_Company_Data::rule( $part, $name );
		$out = array( 'go' => false, 'area' => $r['area'], 'kind' => $r['kind'], 'why' => $r['why'] );
		if ( ( $r['said'] && ! $r['go'] ) || ( 'people' === $part && in_array( $name, self::skip_user_meta(), true ) ) ) {
			$out['kind'] = $out['kind'] ? $out['kind'] : 'state';
			return $out;
		}
		if ( self::is_secret( $name ) && ! self::named_record( $name ) ) {
			$out['kind'] = 'key';
			return $out;
		}
		$out['go'] = true;
		return $out;
	}

	/** Does any app's list name this very post or user setting among the ones that go? */
	private static function named_record( string $name ): bool {
		foreach ( ZDZ_Company_Data::areas() as $list ) {
			if ( isset( $list['goes'][ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A column that holds a key: tokens, secrets, passwords and the columns a value is locked into ("..._enc"). Not
	 * "..._key": in a table that is what a row is found by (job_key, kpi_key), and nothing without it.
	 */
	private static function is_secret_column( string $column ): bool {
		return 1 === preg_match( '/^(?:auth|token|secret|password|pin|p256dh)$|_(?:token|secret|pass|password|pem|enc|pin)$|api_?key|(?:access|refresh|oauth|bearer)_token|client_secret|private_(?:key|pem)|webhook_secret/i', $column );
	}

	/** All Zorderz custom tables present on this install that go. */
	public static function discover_tables(): array {
		global $wpdb;
		$out    = array();
		$prefix = $wpdb->prefix;
		$names  = $wpdb->get_col( 'SHOW TABLES' );
		if ( ! $names ) {
			return $out;
		}
		foreach ( $names as $full ) {
			if ( 0 !== strpos( $full, $prefix ) ) {
				continue; // only this install's tables
			}
			$bare = substr( $full, strlen( $prefix ) ); // e.g. zdz_items
			if ( ! self::is_importable_table( $bare ) ) {
				continue;
			}
			$out[] = $full;
		}
		sort( $out );
		return (array) apply_filters( 'zdz_export_tables', $out );
	}

	/** Tables named as Zorderz names its own that no app here knows: an app that was taken away, or one that says nothing. */
	public static function unknown_tables(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $full ) {
			$bare = 0 === strpos( (string) $full, $wpdb->prefix ) ? substr( (string) $full, strlen( $wpdb->prefix ) ) : '';
			if ( preg_match( '/^z[a-z]{1,8}_[a-z0-9_]+$/', $bare ) && '' === ZDZ_Company_Data::area_of( $bare ) && ! self::begins( $bare, self::table_prefixes() ) ) {
				$out[] = $bare;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * True if the given option or meta name looks like a secret. Three layers, any one is
	 * sufficient: (1) an authoritative exact-name list declared by the owning module,
	 * (2) case-insensitive substring markers, (3) name-ending suffixes. Layered so a new
	 * credential is excluded by default rather than leaking until someone notices. Used by
	 * BOTH export (never emit) and import (never write), so hardening here fixes both.
	 */
	private static function is_secret( string $name ): bool {
		$lc = strtolower( $name );
		if ( in_array( $lc, self::secret_option_names(), true ) ) {
			return true;
		}
		foreach ( self::secret_markers() as $m ) {
			if ( '' !== $m && false !== strpos( $lc, $m ) ) {
				return true;
			}
		}
		foreach ( self::secret_suffixes() as $s ) {
			$len = strlen( $s );
			if ( $len && strlen( $lc ) >= $len && substr( $lc, -$len ) === $s ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Recursively null any array leaf whose KEY looks like a secret, so a credential nested
	 * inside an option value never travels even if the option name itself was not caught.
	 * $hit is set true (by reference) when anything is redacted, for the excluded manifest.
	 *
	 * @param mixed $value
	 * @param bool  $hit
	 * @return mixed
	 */
	private static function redact_secret_values( $value, bool &$hit ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$markers = self::secret_value_keys();
		$out     = array();
		foreach ( $value as $k => $v ) {
			$lc        = strtolower( (string) $k );
			$is_secret = false;
			foreach ( $markers as $m ) {
				// "client_id" is also what a billing system calls a customer's number: digits, and no key.
				if ( '' !== $m && false !== strpos( $lc, $m ) && ! ( 'client_id' === $m && is_scalar( $v ) && preg_match( '/^\d{0,12}$/D', (string) $v ) ) ) {
					$is_secret = true;
					break;
				}
			}
			if ( $is_secret ) {
				$out[ $k ] = null;
				$hit       = true;
			} else {
				$out[ $k ] = self::redact_secret_values( $v, $hit );
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------------- */
	/* Values                                                                  */
	/* ---------------------------------------------------------------------- */

	/** @var string[]|null this site's own keys, opened, with each one as JSON writes it */
	private static $keys = null;

	/** @var array{sealed:int,keys:int,left:array,files:array,quiet:array,uploads:?array} what this run has come across */
	private static $seen = array();

	/** @var array<string,array<int,bool>> table => ids of its rows that stay, as asked so far */
	private static $stay = array();

	/** Begin counting anew: values held back, what was left behind, and the uploads that rows point to. */
	private static function begin(): void {
		self::$seen = array( 'sealed' => 0, 'keys' => 0, 'left' => array(), 'files' => array(), 'quiet' => array(), 'uploads' => self::uploads_pattern() );
		self::$stay = array();
		self::$keys = array();
		foreach ( ZDZ_Company_Data::own_keys() as $k ) {
			self::$keys[] = $k;
			$j            = str_replace( '/', '\/', $k );
			if ( $j !== $k ) {
				self::$keys[] = $j;
			}
		}
	}

	/** Note something left behind, for the page: which app's, of what kind, and how many. */
	private static function leave( string $area, string $kind, string $what, int $n = 1 ): void {
		self::$seen['left'][ $area ][ $kind ][ $what ] = ( self::$seen['left'][ $area ][ $kind ][ $what ] ?? 0 ) + $n;
	}

	/**
	 * One text as it may go: '' when it is a value locked with this site's key; without the locked values and the site's
	 * own keys that stand inside it otherwise. Counts what it took out in $seen.
	 */
	private static function clean_text( string $v, bool $strict = false ): string {
		if ( ! isset( $v[15] ) ) {
			return $v;
		}
		if ( ZDZ_Company_Data::sealed( $v, $strict ) ) {
			self::$seen['sealed'] = ( self::$seen['sealed'] ?? 0 ) + 1;
			return '';
		}
		if ( self::$keys ) {
			$n = 0;
			$w = str_replace( self::$keys, self::KEY_WORDS, $v, $n );
			if ( $n ) {
				self::$seen['keys'] = ( self::$seen['keys'] ?? 0 ) + $n;
				$v                  = $w;
			}
		}
		// A locked value inside a longer text (a JSON cell, a pasted line). JSON writes its slashes as "\/", and they can stand close together.
		if ( strcspn( $v, " \t\n\"'{<" ) !== strlen( $v ) && preg_match( '/(?:[A-Za-z0-9+_-]|\\\\?\/){24}/', $v ) ) {
			$w = preg_replace_callback(
				'/(?<![A-Za-z0-9+\/=_-])(?:(?:v1[so]?|c1[so]|zdzk1:[0-9a-f]{8}):)?(?:[A-Za-z0-9+_-]|\\\\?\/){24,}={0,2}/',
				static function ( $m ) {
					if ( ! ZDZ_Company_Data::sealed( str_replace( '\/', '/', $m[0] ) ) ) {
						return $m[0];
					}
					ZDZ_Data_Portability::count_sealed();
					return '';
				},
				$v
			);
			if ( is_string( $w ) ) {
				$v = $w;
			}
		}
		return $v;
	}

	/** One more locked value held back (called from inside clean_text()). */
	public static function count_sealed(): void {
		self::$seen['sealed'] = ( self::$seen['sealed'] ?? 0 ) + 1;
	}

	/** A text that holds a serialized PHP value is opened, changed and closed again: a length inside it must stay true. */
	private static function in_text( string $v, callable $do ): string {
		if ( function_exists( 'is_serialized' ) && is_serialized( $v ) && preg_match( '/^[aO]:/', $v ) ) {
			$x = @unserialize( $v, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- no class is ever made; the text goes back as it came when it does not open // sentinel:allow no class is ever made (allowed_classes is false)
			if ( is_array( $x ) && false === strpos( $v, 'O:' ) ) {
				$y = self::walk( $x, $do );
				return $y === $x ? $v : serialize( $y ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the cell held a serialized value and holds one again
			}
		}
		return (string) $do( $v );
	}

	/** Every text inside a value, changed by $do. */
	private static function walk( $v, callable $do ) {
		if ( is_string( $v ) ) {
			return self::in_text( $v, $do );
		}
		if ( is_object( $v ) ) {
			$v = get_object_vars( $v ); // JSON has no objects of a class: it goes as a list, as it always did
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) {
				if ( is_string( $x ) || is_array( $x ) || is_object( $x ) ) {
					$v[ $k ] = self::walk( $x, $do );
				}
			}
		}
		return $v;
	}

	/** How this site's uploads are written in a text: [ a word every one of them holds, the pattern ], or null. */
	private static function uploads_pattern(): ?array {
		$up    = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : array();
		$url   = rtrim( (string) preg_replace( '#^https?:#i', '', (string) ( $up['baseurl'] ?? '' ) ), '/' );
		$dir   = rtrim( str_replace( '\\', '/', (string) ( $up['basedir'] ?? '' ) ), '/' );
		$parts = array();
		foreach ( array( $url, $dir ) as $b ) {
			if ( strlen( $b ) > 4 ) {
				$parts[] = preg_quote( $b, '#' );
			}
		}
		$word = basename( $url );
		if ( ! $parts || '' === $word || basename( $dir ) !== $word ) {
			$word = '/';
		}
		return $parts ? array( $word, '#(?:' . implode( '|', $parts ) . ')/([^\s"\'<>?\#|\\\\)]+)#i' ) : null;
	}

	/** Remember the files in this site's uploads that a text points to: they go into the file too. */
	private static function note_files( string $v ): void {
		$p = self::$seen['uploads'] ?? null;
		if ( null === $p || false === strpos( $v, $p[0] ) || ! preg_match_all( $p[1], str_replace( '\/', '/', $v ), $m ) ) {
			return;
		}
		foreach ( $m[1] as $rel ) {
			self::$seen['files'][ $rel ]                 = true;
			self::$seen['files'][ rawurldecode( $rel ) ] = true;
		}
	}

	/* ---------------------------------------------------------------------- */
	/* Collection (export)                                                     */
	/* ---------------------------------------------------------------------- */

	/** What may go of a get_*_meta() result: unserialized, without what stays ($part: 'people' | 'records'). */
	private static function filter_meta( array $meta_raw, string $part ): array {
		$meta = array();
		foreach ( $meta_raw as $k => $vals ) {
			$rule = self::meta_rule( $part, (string) $k );
			if ( ! $rule['go'] ) {
				if ( '' !== $rule['area'] ) {
					self::leave( $rule['area'], $rule['kind'], (string) $k );
				}
				continue;
			}
			foreach ( (array) $vals as $v ) {
				$v = maybe_unserialize( $v );
				self::walk( $v, array( __CLASS__, 'look_for_files' ) );
				$hit = false;
				$was = self::$seen['sealed'] ?? 0;
				$new = self::walk( self::redact_secret_values( $v, $hit ), array( __CLASS__, 'clean_setting' ) );
				if ( $hit || ( self::$seen['sealed'] ?? 0 ) > $was ) {
					self::leave( $rule['area'], $hit ? 'key' : 'sealed', (string) $k );
					if ( '' === $new ) {
						continue; // the whole of it was one locked value
					}
				}
				$meta[ $k ][] = $new;
			}
		}
		return $meta;
	}

	/** clean_text(), asked strictly: what a setting holds is short and known, so a long run nobody can open is a key. */
	public static function clean_setting( $v ): string {
		return self::clean_text( (string) $v, true );
	}

	/** Every Zorderz option on this site: [ name, value ] rows, or names alone. */
	private static function option_rows( bool $values ): array {
		global $wpdb;
		$where  = array();
		$params = array();
		foreach ( array_unique( array_merge( self::option_prefixes(), self::area_prefixes() ) ) as $p ) {
			$where[]  = 'option_name LIKE %s';
			$params[] = $wpdb->esc_like( $p ) . '%';
		}
		$what = $values ? 'option_name, option_value, autoload' : 'option_name';
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$what} FROM {$wpdb->options} WHERE " . implode( ' OR ', $where ) . ' ORDER BY option_name', $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- fixed words and one placeholder for each prefix
	}

	/** Zorderz options, unserialized, without what stays. */
	private static function collect_options( array &$excluded ): array {
		$out = array();
		foreach ( self::option_rows( true ) as $row ) {
			$name = $row['option_name'];
			$rule = self::option_rule( $name );
			if ( ! $rule['go'] ) {
				if ( '' !== $rule['kind'] ) {
					self::leave( $rule['area'], $rule['kind'], $name );
					if ( 'key' === $rule['kind'] ) {
						$excluded[] = $name;
					}
				}
				continue;
			}
			// Even under a harmless name, a leaf whose key says that it is a secret goes out empty (an OAuth bundle), and
			// so does every value locked with this site's own key.
			$val = maybe_unserialize( $row['option_value'] );
			$hit = false;
			if ( is_array( $val ) ) {
				foreach ( ZDZ_Company_Data::parts( $name ) as $key => $instead ) {
					if ( array_key_exists( $key, $val ) ) {
						$val[ $key ] = $instead;
						$hit         = true;
					}
				}
			}
			$parts = $hit;
			$val   = self::redact_secret_values( $val, $hit );
			$was   = self::$seen['sealed'] ?? 0;
			$val   = self::walk( $val, array( __CLASS__, 'clean_setting' ) );
			$shut  = ( self::$seen['sealed'] ?? 0 ) > $was;
			if ( ( $hit && ! $parts ) || $shut ) {
				$excluded[] = $name . ' (secret value redacted)';
				self::leave( $rule['area'], $shut ? 'sealed' : 'key', $name );
			}
			if ( $shut && '' === $val ) {
				continue; // the whole setting was one locked value: the other site has none, not an empty one
			}
			if ( in_array( $row['autoload'] ?? 'yes', array( 'no', 'off', 'auto-off' ), true ) ) {
				self::$seen['quiet'][] = $name; // only read when it is asked for: a long list must not come along with every page
			}
			if ( 'zdz_business_profile' === $name && is_array( $val ) ) {
				$val = self::portable_logo_urls( $val, self::uploads_base_url(), 'out' );
			}
			self::walk( $val, array( __CLASS__, 'look_for_files' ) );
			$out[ $name ] = $val;
		}
		return $out;
	}

	/** walk()'s way to note_files(): the text itself is not changed. */
	public static function look_for_files( $v ): string {
		self::note_files( (string) $v );
		return (string) $v;
	}

	/** The site's uploads address, without a trailing slash ('' when WordPress cannot say). */
	private static function uploads_base_url(): string {
		if ( ! function_exists( 'wp_get_upload_dir' ) ) {
			return '';
		}
		$dir = wp_get_upload_dir();
		return rtrim( (string) ( $dir['baseurl'] ?? '' ), '/' );
	}

	/**
	 * Make the Business Profile's logo addresses travel with the bundle. A logo is stored as a
	 * full address on this site; a bundle restored on another site would still point here. On
	 * the way out, an address inside this site's uploads becomes "{uploads}/2026/08/logo.png"
	 * (the files travel in the bundle's uploads/ folder); on the way in, "{uploads}/" becomes
	 * the restoring site's own uploads address. An address elsewhere is left as it is.
	 *
	 * @param array  $profile   The zdz_business_profile option.
	 * @param string $base      This site's uploads address, no trailing slash.
	 * @param string $direction 'out' (export) or 'in' (import).
	 */
	public static function portable_logo_urls( array $profile, string $base, string $direction ): array {
		if ( empty( $profile['brand']['logo'] ) || ! is_array( $profile['brand']['logo'] ) || '' === $base ) {
			return $profile;
		}
		$token = '{uploads}/';
		// The same uploads folder may be written with either scheme, or with none.
		$bare  = preg_replace( '#^(?:https?:)?//#i', '//', $base ) . '/';
		$map   = function ( $v ) use ( $token, $base, $bare, $direction ) {
			if ( ! is_string( $v ) || '' === $v ) {
				return $v;
			}
			if ( 'in' === $direction ) {
				return 0 === strpos( $v, $token ) ? $base . '/' . ltrim( substr( $v, strlen( $token ) ), '/' ) : $v;
			}
			$v_bare = preg_replace( '#^(?:https?:)?//#i', '//', $v );
			return 0 === stripos( $v_bare, $bare ) ? $token . substr( $v_bare, strlen( $bare ) ) : $v;
		};
		foreach ( $profile['brand']['logo'] as $slot => $val ) {
			if ( is_array( $val ) ) {
				foreach ( $val as $ink => $url ) {
					$profile['brand']['logo'][ $slot ][ $ink ] = $map( $url );
				}
			} else {
				$profile['brand']['logo'][ $slot ] = $map( $val );
			}
		}
		return $profile;
	}

	/** Column names for a table (for scrubbing and for import filtering). */
	private static function columns_for( string $table ): array {
		global $wpdb;
		$cols = $wpdb->get_col( 'SHOW COLUMNS FROM `' . str_replace( '`', '', $table ) . '`', 0 );
		return $cols ? $cols : array();
	}

	/**
	 * A table's columns: name => [ type, null (may it be empty?), default, key ]. The type is '' when the database does not
	 * say (a stand-in in a test).
	 *
	 * @return array<string,array{type:string,null:bool,default:?string,extra:string}>
	 */
	private static function columns( string $table ): array {
		global $wpdb;
		$out  = array();
		$name = str_replace( '`', '', $table );
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$name}`", ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $name is a table of this site ($wpdb->prefix plus letters, digits and underscores)
			if ( isset( $c['Field'] ) ) {
				$out[ $c['Field'] ] = array(
					'type'    => strtolower( (string) ( $c['Type'] ?? '' ) ),
					'null'    => 'NO' !== strtoupper( (string) ( $c['Null'] ?? 'YES' ) ),
					'default' => $c['Default'] ?? null,
					'key'     => (string) ( $c['Key'] ?? '' ),
				);
			}
		}
		if ( ! $out ) {
			foreach ( self::columns_for( $table ) as $c ) {
				$out[ $c ] = array( 'type' => '', 'null' => true, 'default' => null, 'key' => '' );
			}
		}
		return $out;
	}

	/** What an emptied cell holds: nothing where the column allows it, else the plainest value of its type. */
	private static function nothing( array $column ) {
		if ( $column['null'] ) {
			return null;
		}
		if ( preg_match( '/int|decimal|float|double|numeric|real|bit|bool/', $column['type'] ) ) {
			return 0;
		}
		if ( preg_match( '/^(datetime|timestamp)/', $column['type'] ) ) {
			return '1970-01-01 00:00:01';
		}
		return 0 === strpos( $column['type'], 'date' ) ? '1970-01-01' : '';
	}

	/** The one whole number a table's rows are found by, or '' when there is none. */
	private static function id_of( array $cols ): string {
		$by = array_keys( array_filter( $cols, static function ( $f ) { return 'PRI' === $f['key']; } ) );
		return 1 === count( $by ) && preg_match( '/int/', $cols[ $by[0] ]['type'] ) ? (string) $by[0] : '';
	}

	/**
	 * Which rows of a table stay behind, by its app's list, as conditions a statement asks with (any of them): rows of a
	 * kind that stays ("rows": a test visit), and rows that hang on one of those ("belongs": who takes part in it).
	 *
	 * @return string[]
	 * @throws RuntimeException When the database does not answer: rows that must stay would go.
	 */
	private static function stay_where( string $bare, array $cols ): array {
		global $wpdb;
		$out  = array();
		$only = ZDZ_Company_Data::of_table( 'rows', $bare );
		if ( $only && isset( $cols[ $only[0] ] ) ) {
			$out[] = $wpdb->prepare( "COALESCE( CONCAT( `{$only[0]}`, '' ), '' ) NOT IN (" . implode( ', ', array_fill( 0, count( $only[1] ), '%s' ) ) . ')', $only[1] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- a column the database itself named (columns()); the values are placeholders
		}
		foreach ( (array) ZDZ_Company_Data::of_table( 'belongs', $bare ) as $c => $parent ) {
			foreach ( isset( $cols[ $c ] ) ? array_chunk( array_keys( self::staying( (string) $parent ) ), 500 ) : array() as $some ) {
				$out[] = "`{$c}` IS NOT NULL AND `{$c}` IN (" . implode( ', ', array_map( 'intval', $some ) ) . ')';
			}
		}
		return $out;
	}

	/**
	 * The ids of a table's rows that stay behind (stay_where()). Few by nature. A table that no list names is not asked.
	 *
	 * @return array<int,bool>
	 * @throws RuntimeException When the database does not answer.
	 */
	private static function staying( string $bare ): array {
		global $wpdb;
		if ( isset( self::$stay[ $bare ] ) ) {
			return self::$stay[ $bare ];
		}
		self::$stay[ $bare ] = array(); // a table that hangs on itself ends here
		if ( ! ZDZ_Company_Data::of_table( 'rows', $bare ) && ! ZDZ_Company_Data::of_table( 'belongs', $bare ) ) {
			return array();
		}
		$table = $wpdb->prefix . $bare;
		$cols  = self::columns( $table );
		$id    = self::id_of( $cols );
		$out   = array();
		foreach ( '' === $id ? array() : self::stay_where( $bare, $cols ) as $where ) {
			$wpdb->last_error = '';
			$ids              = $wpdb->get_col( "SELECT `{$id}` FROM `{$table}` WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- a table and a column the database itself named; the condition is stay_where()'s own
			if ( ! is_array( $ids ) || '' !== (string) $wpdb->last_error ) {
				/* translators: %s: a table's name */
				throw new RuntimeException( sprintf( __( 'The table %s could not be read to its end.', 'zorderz' ), $bare ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
			}
			foreach ( $ids as $i ) {
				$out[ (int) $i ] = true;
			}
		}
		return self::$stay[ $bare ] = $out;
	}

	/** How many rows of a table go, for the page: all of them but the ones its list keeps here. */
	private static function going( string $bare ): int {
		global $wpdb;
		$table = $wpdb->prefix . $bare;
		$where = array();
		if ( ZDZ_Company_Data::of_table( 'rows', $bare ) || ZDZ_Company_Data::of_table( 'belongs', $bare ) ) {
			try {
				$where = self::stay_where( $bare, self::columns( $table ) );
			} catch ( RuntimeException $e ) {
				unset( $e ); // the page counts a few too many: the file itself is not made while this cannot be read
			}
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" . ( $where ? ' WHERE NOT ( ( ' . implode( ' ) OR ( ', $where ) . ' ) )' : '' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- a table this database itself listed, held to this site's prefix and the platform's own names (discover_tables()); the conditions are stay_where()'s own
	}

	/** Of what kind the rows of a table that stay are: what its list says, or the list of the table they hang on. */
	private static function staying_kind( string $bare, int $deep = 0 ): string {
		$only = ZDZ_Company_Data::of_table( 'rows', $bare );
		if ( $only || $deep > 4 ) {
			return (string) ( $only[2] ?? 'own' );
		}
		foreach ( (array) ZDZ_Company_Data::of_table( 'belongs', $bare ) as $parent ) {
			return self::staying_kind( (string) $parent, $deep + 1 );
		}
		return 'own';
	}

	/**
	 * The rows of a table that go, as they go, read a page at a time: rows an app holds back are left out, columns that
	 * stay are empty, and no cell holds a locked value or one of this site's keys.
	 *
	 * @throws RuntimeException When the table cannot be read to its end: a short file must never look whole.
	 */
	private static function read_rows( string $table, string $bare, array &$held ): Generator {
		global $wpdb;
		$cols  = self::columns( $table );
		$area  = ZDZ_Company_Data::area_of( $bare );
		$empty = array();
		foreach ( $cols as $c => $f ) {
			$why = ZDZ_Company_Data::column( $bare, (string) $c );
			if ( $why ) {
				$empty[ $c ] = $why[0];
			} elseif ( self::is_secret_column( (string) $c ) && ! ZDZ_Company_Data::named( $bare . '.' . $c ) ) {
				$empty[ $c ] = 'key';
			}
		}
		$only = ZDZ_Company_Data::of_table( 'rows', $bare ); // [ column, [ values ], kind, why ]
		$only = $only && isset( $cols[ $only[0] ] ) ? $only : null;
		$on   = array(); // column => ids of the rows it may not hang on
		foreach ( (array) ZDZ_Company_Data::of_table( 'belongs', $bare ) as $c => $parent ) {
			$ids = isset( $cols[ $c ] ) ? self::staying( (string) $parent ) : array();
			if ( $ids ) {
				$on[ $c ] = $ids;
			}
		}
		$by   = array_keys( array_filter( $cols, static function ( $f ) { return 'PRI' === $f['key']; } ) );
		// A table with one whole number for its key is read on from the last one seen; any other by position.
		$num  = self::id_of( $cols );
		$sort = $by ? ' ORDER BY `' . implode( '`, `', $by ) . '`' : '';
		$last = null;
		$at   = 0;
		do {
			$from = '' !== $num && null !== $last ? " WHERE `{$num}` > {$last}" : '';
			$skip = '' === $num && $at ? ' OFFSET ' . (int) $at : '';
			$rows = $wpdb->get_results( "SELECT * FROM `{$table}`{$from}{$sort} LIMIT " . (int) self::PAGE . $skip, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- a table and columns the database itself named, and whole numbers
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				/* translators: %s: a table's name */
				throw new RuntimeException( sprintf( __( 'The table %s could not be read to its end.', 'zorderz' ), $bare ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
			}
			$n   = count( $rows );
			$at += $n;
			if ( $n && '' !== $num ) {
				$last = (int) $rows[ $n - 1 ][ $num ];
			}
			if ( $only || $on ) {
				$keep = array_values( array_filter( $rows, static function ( $r ) use ( $only, $on ) {
					foreach ( $on as $c => $ids ) {
						if ( isset( $ids[ (int) ( $r[ $c ] ?? 0 ) ] ) ) {
							return false;
						}
					}
					return ! $only || in_array( (string) ( $r[ $only[0] ] ?? '' ), $only[1], true );
				} ) );
				if ( count( $keep ) < count( $rows ) ) {
					self::leave( $area, self::staying_kind( $bare ), $bare, count( $rows ) - count( $keep ) );
				}
				$rows = $keep;
			}
			/**
			 * An app may hold rows of its own tables back (what one person wrote for themselves alone). It returns the rows
			 * that may go; how many stayed behind is listed with everything else left out of the file. A long table is asked
			 * about a page of rows at a time.
			 */
			$kept = apply_filters( 'zdz_export_table_rows', $rows, $bare );
			if ( is_array( $kept ) && count( $kept ) <= count( $rows ) ) {
				if ( count( $kept ) < count( $rows ) ) {
					$held[ $bare ] = ( $held[ $bare ] ?? 0 ) + count( $rows ) - count( $kept );
				}
				$rows = array_values( $kept );
			}
			foreach ( $rows as $r ) {
				foreach ( $r as $c => $v ) {
					if ( isset( $empty[ $c ] ) ) {
						if ( null !== $v && '' !== $v && '0' !== $v ) {
							self::leave( $area, $empty[ $c ], $bare . '.' . $c );
						}
						$r[ $c ] = isset( $cols[ $c ] ) ? self::nothing( $cols[ $c ] ) : null;
					} elseif ( is_string( $v ) && isset( $v[15] ) ) {
						self::note_files( $v );
						$w = self::in_text( $v, array( __CLASS__, 'clean_cell' ) );
						if ( $w !== $v ) {
							$r[ $c ] = '' === $w && isset( $cols[ $c ] ) ? self::nothing( $cols[ $c ] ) : $w;
							self::leave( $area, 'key', $bare . '.' . $c );
						}
					}
				}
				yield $r;
			}
		} while ( $n >= self::PAGE );
	}

	/** clean_text() as in_text() calls it. */
	public static function clean_cell( $v ): string {
		return self::clean_text( (string) $v );
	}

	/** What rows apps held back look like in the list of what was left out. */
	private static function held_words( array $held, array &$excluded ): void {
		foreach ( $held as $bare => $n ) {
			$excluded[] = $bare . ' (' . $n . ' private rows)';
			self::leave( ZDZ_Company_Data::area_of( $bare ), ZDZ_Company_Data::held( $bare ), $bare, $n );
		}
	}

	/** Rows for every Zorderz table that goes, all of them in memory: for a file without PHP's zip extension. */
	private static function collect_tables( array &$excluded ): array {
		global $wpdb;
		$out  = array();
		$held = array();
		foreach ( self::discover_tables() as $table ) {
			$bare         = substr( $table, strlen( $wpdb->prefix ) );
			$out[ $bare ] = iterator_to_array( self::read_rows( $table, $bare, $held ), false );
		}
		self::held_words( $held, $excluded );
		return $out;
	}

	/**
	 * WordPress users with roles + meta (the Party roster). Core fields are read
	 * straight from the users table via $wpdb, because get_users() does not give user_pass on every host - and the password hash
	 * is what lets logins survive the move. The bundle therefore contains password
	 * hashes: it is admin-only, but treat the file as sensitive. A link to reset a
	 * password that was under way (user_activation_key) stays behind.
	 */
	private static function collect_users(): array {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->users}", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$id    = (int) $row['ID'];
			$wpu   = new WP_User( $id );
			$meta  = self::filter_meta( (array) get_user_meta( $id ), 'people' );
			$out[] = array(
				'ID'                  => $id,
				'user_login'          => $row['user_login'],
				'user_pass'           => $row['user_pass'], // hash straight from the table; lets logins survive the move
				'user_nicename'       => $row['user_nicename'],
				'user_email'          => $row['user_email'],
				'user_url'            => $row['user_url'],
				'user_registered'     => $row['user_registered'],
				'user_activation_key' => '',
				'user_status'         => isset( $row['user_status'] ) ? $row['user_status'] : 0,
				'display_name'        => $row['display_name'],
				'roles'               => array_values( (array) $wpu->roles ),
				'meta'                => $meta,
			);
		}
		return $out;
	}

	/**
	 * Attachment posts, WordPress' own three meta values (so that logo and document references resolve once the files are
	 * there) and whatever a Zorderz app has marked the file with (which chat it belongs to, which document it is).
	 */
	private static function collect_attachments(): array {
		global $wpdb;
		$out  = array();
		$rows = (array) $wpdb->get_results(
			"SELECT ID, post_author, post_date, post_date_gmt, post_title, post_excerpt, post_status, post_name, post_parent, post_mime_type, guid, post_content FROM {$wpdb->posts} WHERE post_type = 'attachment' ORDER BY ID",
			ARRAY_A
		);
		foreach ( array_chunk( $rows, self::PAGE ) as $page ) {
			update_meta_cache( 'post', array_map( 'intval', array_column( $page, 'ID' ) ) );
			foreach ( $page as $row ) {
				$id   = (int) $row['ID'];
				$meta = array(
					'_wp_attached_file'        => get_post_meta( $id, '_wp_attached_file', true ),
					'_wp_attachment_metadata'  => get_post_meta( $id, '_wp_attachment_metadata', true ),
					'_wp_attachment_image_alt' => get_post_meta( $id, '_wp_attachment_image_alt', true ),
				);
				$ours = array();
				foreach ( (array) get_post_meta( $id ) as $k => $vals ) {
					if ( '' !== ZDZ_Company_Data::area_of( (string) $k ) ) {
						$ours[ $k ] = $vals;
					}
				}
				foreach ( $ours ? self::filter_meta( $ours, 'records' ) : array() as $k => $vals ) {
					$meta[ $k ] = end( $vals );
				}
				$row['meta'] = $meta;
				$out[]       = $row;
				wp_cache_delete( $id, 'post_meta' ); // tens of thousands of photos would otherwise all stay in memory
			}
		}
		return $out;
	}

	/**
	 * Map of uploads-relative path => absolute path for every file that backs an
	 * attachment (the original plus each generated thumbnail size). The export adds
	 * these to the zip so media resolves on the target with no manual copy of
	 * wp-content/uploads.
	 */
	private static function attachment_files(): array {
		$files = array();
		$up    = wp_get_upload_dir();
		$base  = trailingslashit( $up['basedir'] );
		$ids   = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
		$ids   = array_map( 'intval', (array) $ids );
		foreach ( $ids as $n => $id ) {
			if ( 0 === $n % 500 ) { // what WordPress keeps of 500 items is read together, and the 500 before them are let go
				foreach ( $n ? array_slice( $ids, $n - 500, 500 ) : array() as $done ) {
					wp_cache_delete( $done, 'post_meta' );
				}
				update_meta_cache( 'post', array_slice( $ids, $n, 500 ) );
			}
			$rel = get_post_meta( $id, '_wp_attached_file', true );
			if ( ! $rel ) {
				continue;
			}
			if ( is_file( $base . $rel ) ) {
				$files[ $rel ] = $base . $rel;
			}
			$meta = wp_get_attachment_metadata( $id );
			if ( empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
				continue;
			}
			$dir = dirname( $rel );
			$dir = ( '.' === $dir || '' === $dir ) ? '' : trailingslashit( $dir ); // '2026/08/' or '' for a root file
			foreach ( $meta['sizes'] as $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$srel = $dir . $size['file'];
				if ( is_file( $base . $srel ) ) {
					$files[ $srel ] = $base . $srel;
				}
			}
		}
		return $files;
	}

	/**
	 * Files in uploads that a row or a setting points to although they are no attachment (a supplier's invoice, a
	 * transcript): uploads-relative path => absolute path. Only what WordPress lets anybody upload, and only inside uploads.
	 */
	private static function pointed_files(): array {
		$up   = wp_get_upload_dir();
		$base = realpath( (string) $up['basedir'] );
		$out  = array();
		if ( ! $base ) {
			return $out;
		}
		$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
		foreach ( array_keys( self::$seen['files'] ?? array() ) as $rel ) {
			$rel = (string) $rel;
			$ft  = self::is_safe_upload_relpath( $rel ) ? wp_check_filetype( $rel ) : array();
			if ( empty( $ft['ext'] ) || empty( $ft['type'] ) ) {
				continue;
			}
			$abs = realpath( $base . $rel );
			if ( $abs && is_file( $abs ) && 0 === strpos( str_replace( '\\', '/', $abs ), $base ) ) {
				$out[ $rel ] = $abs;
			}
		}
		return $out;
	}

	/** Every file of the folders apps keep for themselves: "area/folder/path" => absolute path. */
	private static function folder_files(): array {
		$out = array();
		foreach ( ZDZ_Company_Data::folders() as $key => $f ) {
			$dir = realpath( $f['dir'] );
			if ( ! $dir || ! is_dir( $dir ) || ! is_readable( $dir ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
			$it->setMaxDepth( 5 );
			foreach ( $it as $file ) {
				$rel = ltrim( str_replace( '\\', '/', substr( (string) $file, strlen( $dir ) ) ), '/' );
				if ( $file->isLink() || ! $file->isFile() || ! self::is_folder_file( $rel, $f['types'] ) ) {
					continue;
				}
				$out[ $key . '/' . $rel ] = (string) $file;
			}
		}
		ksort( $out );
		return $out;
	}

	/** May a file of this name lie in an app's folder whose files have these endings? No path out of it, nothing hidden. PURE. */
	public static function is_folder_file( string $rel, array $types ): bool {
		if ( ! self::is_safe_upload_relpath( $rel ) || preg_match( '#(?:^|/)\.|[\x00-\x1f]#', $rel ) ) {
			return false;
		}
		// Every ending counts: "a.php.pdf" is refused, for a server set up badly runs it.
		$ends = explode( '.', strtolower( basename( $rel ) ) );
		array_shift( $ends );
		return $ends && in_array( end( $ends ), $types, true ) && ! preg_grep( '/^(?:php\d?|phtml|phar|phps|pht|cgi|pl|py|sh|asp|aspx|jsp|htaccess)$/', $ends );
	}

	/** Zorderz-owned custom post types: posts + all postmeta, preserving ids. */
	private static function collect_cpts(): array {
		global $wpdb;
		$out   = array();
		$types = get_post_types( array( '_builtin' => false ), 'names' );
		foreach ( (array) $types as $pt ) {
			if ( 'attachment' === $pt || ! self::is_zorderz_object( $pt ) ) {
				continue; // attachments are handled separately; skip non-Zorderz types
			}
			$rule = self::post_rule( $pt );
			if ( ! $rule['go'] ) {
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft'", $pt ) );
				if ( $n ) {
					self::leave( $rule['area'], $rule['kind'], $pt, $n );
				}
				continue;
			}
			$rows  = array();
			$posts = get_posts( array(
				'post_type'   => $pt,
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			) );
			foreach ( (array) $posts as $p ) {
				$meta = self::filter_meta( (array) get_post_meta( $p->ID ), 'records' );
				foreach ( ZDZ_Company_Data::takes( $pt ) as $key => $x ) {
					$meta[ $key ] = array( is_callable( $x[0] ?? null ) ? call_user_func( $x[0], (int) $p->ID ) : ( $x[1] ?? '' ) );
				}
				self::note_files( (string) $p->post_content );
				$rows[] = array(
					'ID'            => (int) $p->ID,
					'post_author'   => $p->post_author,
					'post_date'     => $p->post_date,
					'post_date_gmt' => $p->post_date_gmt,
					'post_modified'     => $p->post_modified,
					'post_modified_gmt' => $p->post_modified_gmt,
					'post_title'    => self::clean_text( (string) $p->post_title ),
					'post_content'  => self::clean_text( (string) $p->post_content ),
					'post_excerpt'  => self::clean_text( (string) $p->post_excerpt ),
					'post_status'   => $p->post_status,
					'post_name'     => $p->post_name,
					'post_parent'   => (int) $p->post_parent,
					'menu_order'    => (int) $p->menu_order,
					'post_type'     => $p->post_type,
					'meta'          => $meta,
				);
			}
			$out[ $pt ] = $rows;
		}
		return $out;
	}

	/** Zorderz-owned taxonomies: terms + term meta (e.g. item subtype scope/priority/type). */
	private static function collect_taxonomies(): array {
		$out   = array();
		$taxes = get_taxonomies( array( '_builtin' => false ), 'names' );
		foreach ( (array) $taxes as $tax ) {
			if ( ! self::is_zorderz_object( $tax ) ) {
				continue;
			}
			$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			$rows = array();
			foreach ( (array) $terms as $t ) {
				$meta = self::filter_meta( (array) get_term_meta( $t->term_id ), 'records' );
				$rows[] = array(
					'term_id'     => (int) $t->term_id,
					'name'        => $t->name,
					'slug'        => $t->slug,
					'description' => $t->description,
					'parent'      => (int) $t->parent,
					'meta'        => $meta,
				);
			}
			$out[ $tax ] = $rows;
		}
		return $out;
	}

	/** Everything but the tables' rows: the head and all that is short enough to be held in memory at once. */
	private static function collect_rest( array &$excluded ): array {
		global $wpdb;
		$up      = wp_get_upload_dir();
		$options = self::collect_options( $excluded );
		$users   = self::collect_users();
		$attach  = self::collect_attachments();
		$cpts    = self::collect_cpts();
		$taxes   = self::collect_taxonomies();

		$wp_settings = array();
		foreach ( self::portable_wp_settings() as $name ) {
			$val = get_option( $name, null );
			if ( null !== $val ) {
				$wp_settings[ $name ] = $val;
			}
		}
		return array(
			'zorderz_data_bundle' => array(
				'format_version'  => self::FORMAT_VERSION,
				'generated_at'    => gmdate( 'c' ),
				'source_url'      => home_url(),
				'zorderz_version' => defined( 'ZDZ_THEME_VER_FLOOR' ) ? ZDZ_THEME_VER_FLOOR : '',
				'wp_version'      => get_bloginfo( 'version' ),
				'table_prefix'    => $wpdb->prefix,
				// where this site keeps its files: the importing site puts its own in their place
				'uploads_url'     => rtrim( (string) $up['baseurl'], '/' ),
				'uploads_dir'     => rtrim( str_replace( '\\', '/', (string) $up['basedir'] ), '/' ),
				'folders'         => array_map( static function ( $f ) { return $f['dir']; }, ZDZ_Company_Data::folders() ),
			),
			'manifest'    => array(
				'options'     => count( $options ),
				'tables'      => array(),
				'users'       => count( $users ),
				'attachments' => count( $attach ),
				'post_types'  => array_map( 'count', $cpts ),
				'taxonomies'  => array_map( 'count', $taxes ),
				'wp_settings' => count( $wp_settings ),
			),
			'options'     => $options,
			'wp_settings' => $wp_settings,
			'users'       => $users,
			'attachments' => $attach,
			'post_types'  => $cpts,
			'taxonomies'  => $taxes,
		);
	}

	/** The last lines of a bundle: how many rows each table gave, and what was left out and why. */
	private static function close_bundle( array $bundle, array $table_counts, array $excluded ): array {
		$bundle['manifest']['tables'] = $table_counts;
		$bundle['excluded']           = array(
			'reason' => 'Keys, sign-ins, this site\'s own state and what apps fetch again are never exported. Re-connect services on the new install.',
			'items'  => array_values( array_unique( $excluded ) ),
		);
		$bundle['not_autoloaded']     = self::$seen['quiet'] ?? array();
		$bundle['left']               = self::$seen['left'] ?? array();
		return $bundle;
	}

	/** Assemble the full export bundle in memory, rows included, with a manifest of counts. */
	public static function build_bundle(): array {
		self::begin();
		$excluded         = array();
		$bundle           = self::collect_rest( $excluded );
		$bundle['tables'] = self::collect_tables( $excluded );
		return self::close_bundle( $bundle, array_map( 'count', $bundle['tables'] ), $excluded );
	}

	/* ---------------------------------------------------------------------- */
	/* The file (export)                                                       */
	/* ---------------------------------------------------------------------- */

	/**
	 * A value as one line of JSON.
	 *
	 * @throws RuntimeException When it cannot be written as JSON at all.
	 */
	private static function line( $value, int $more = 0 ): string {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | $more;
		$json  = wp_json_encode( $value, $flags );
		if ( ! is_string( $json ) ) {
			$json = json_encode( $value, $flags | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() gave up on a broken character; this puts a question mark there instead of losing the row
		}
		if ( ! is_string( $json ) ) {
			throw new RuntimeException( __( 'A record could not be written into the file.', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
		}
		return $json;
	}

	/**
	 * Make the file on this server's disk. The rows go through temporary files a page at a time, so what a long table needs
	 * is room on the disk and not in memory. Whoever calls deletes the file.
	 *
	 * @return array{path:string,name:string,type:string,summary:array}
	 * @throws RuntimeException When anything could not be read or written: a short file must never look whole.
	 */
	private static function make_file(): array {
		global $wpdb;
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$name = 'zorderz-data-' . sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Ymd-His' );
		$path = (string) wp_tempnam( 'zorderz-data' );
		if ( '' === $path ) {
			throw new RuntimeException( __( 'This server has no room for a temporary file.', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
		}
		$pieces = array( $path );
		$done   = false;
		try {
			if ( ! class_exists( 'ZipArchive' ) ) {
				$bundle = self::build_bundle();
				if ( false === file_put_contents( $path, self::line( $bundle, JSON_PRETTY_PRINT ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file of this request
					throw new RuntimeException( __( 'This server has no room for a temporary file.', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
				}
				$done = true;
				return array( 'path' => $path, 'name' => $name . '.json', 'type' => 'application/json; charset=utf-8', 'summary' => self::summary( $bundle, 0, array(), (int) filesize( $path ) ) );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( __( 'The file could not be begun on this server.', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
			}
			self::begin();
			$excluded = array();
			$held     = array();
			$counts   = array();
			$bundle   = self::collect_rest( $excluded );
			foreach ( self::discover_tables() as $table ) {
				$bare            = substr( $table, strlen( $wpdb->prefix ) );
				$counts[ $bare ] = 0;
				$fh              = null;
				foreach ( self::read_rows( $table, $bare, $held ) as $row ) {
					if ( null === $fh ) {
						$pieces[] = $piece = (string) wp_tempnam( 'zdz-' . $bare );
						$fh       = '' !== $piece ? fopen( $piece, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a temporary file of this request, written row by row
						if ( ! $fh ) {
							throw new RuntimeException( __( 'This server has no room for a temporary file.', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
						}
					}
					$line = self::line( $row ) . "\n";
					if ( strlen( $line ) !== fwrite( $fh, $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the same temporary file
						throw new RuntimeException( __( 'This server\'s disk is full.', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
					}
					++$counts[ $bare ];
				}
				if ( $fh ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the same temporary file
					$zip->addFile( $piece, 'tables/' . $bare . '.jsonl' );
				}
			}
			self::held_words( $held, $excluded );
			$bundle = self::close_bundle( $bundle, $counts, $excluded );
			$zip->addFromString( 'zorderz-data.json', self::line( $bundle, JSON_PRETTY_PRINT ) );
			$media = self::attachment_files();
			$at    = rtrim( str_replace( '\\', '/', (string) realpath( (string) wp_get_upload_dir()['basedir'] ) ), '/' ) . '/';
			$own   = array();
			$there = array();
			foreach ( self::folder_files() as $rel => $abs ) {
				$abs = str_replace( '\\', '/', $abs );
				if ( 0 === strpos( $abs, $at ) && isset( $media[ substr( $abs, strlen( $at ) ) ] ) ) {
					continue; // it is in the media library too, and goes with that
				}
				$zip->addFile( $abs, 'files/' . $rel );
				$there[ $abs ] = true;
				$area          = substr( $rel, 0, (int) strpos( $rel, '/' ) );
				$own[ $area ]  = ( $own[ $area ] ?? 0 ) + 1;
			}
			foreach ( self::pointed_files() as $rel => $abs ) {
				if ( ! isset( $there[ str_replace( '\\', '/', $abs ) ] ) ) {
					$media[ $rel ] = $abs;
				}
			}
			foreach ( $media as $rel => $abs ) {
				$zip->addFile( $abs, 'uploads/' . $rel );
			}
			$n = count( $media );
			if ( ! $zip->close() ) {
				throw new RuntimeException( __( 'The file could not be finished. Is there room on this server\'s disk?', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed as it stands: handle_export() hands it to the page, which escapes it
			}
			clearstatcache( true, $path );
			$done = true;
			return array( 'path' => $path, 'name' => $name . '.zip', 'type' => 'application/zip', 'summary' => self::summary( $bundle, $n, $own, (int) filesize( $path ) ) );
		} finally {
			foreach ( $done ? array_slice( $pieces, 1 ) : $pieces as $piece ) {
				if ( '' !== $piece && is_file( $piece ) ) {
					unlink( $piece ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- temporary files this request made
				}
			}
		}
	}

	/**
	 * What a file holds, app by app, for the page: areas [ label, rows, settings, files ], people, media, and what was left.
	 * Counts only: no record, no name.
	 */
	private static function summary( array $bundle, int $media_files, array $own_files, int $bytes ): array {
		$areas = array();
		$add   = static function ( string $area, string $what, int $n ) use ( &$areas ) {
			if ( ! isset( $areas[ $area ] ) ) {
				$areas[ $area ] = array( 'rows' => 0, 'settings' => 0, 'files' => 0 );
			}
			$areas[ $area ][ $what ] += $n;
		};
		foreach ( $bundle['manifest']['tables'] as $bare => $n ) {
			$add( ZDZ_Company_Data::area_of( (string) $bare ), 'rows', (int) $n );
		}
		foreach ( array_keys( $bundle['options'] ) as $name ) {
			$add( ZDZ_Company_Data::area_of( (string) $name ), 'settings', 1 );
		}
		foreach ( array( 'post_types', 'taxonomies' ) as $kind ) {
			foreach ( $bundle['manifest'][ $kind ] as $name => $n ) {
				$add( ZDZ_Company_Data::area_of( (string) $name ), 'rows', (int) $n );
			}
		}
		foreach ( $own_files as $area => $n ) {
			$add( (string) $area, 'files', (int) $n );
		}
		return array(
			'at'          => time(),
			'bytes'       => $bytes,
			'areas'       => $areas,
			'people'      => (int) $bundle['manifest']['users'],
			'media'       => (int) $bundle['manifest']['attachments'],
			'media_files' => $media_files,
			'wp_settings' => (int) $bundle['manifest']['wp_settings'],
			'left'        => self::$seen['left'] ?? array(),
			'keys'        => (int) ( self::$seen['keys'] ?? 0 ),
		);
	}

	/** Cheap counts for the admin preview (no full data build). */
	public static function manifest_counts(): array {
		global $wpdb;
		self::$stay = array();
		$settings   = array();
		$left       = array();
		foreach ( self::option_rows( false ) as $row ) {
			$rule = self::option_rule( (string) $row['option_name'] );
			if ( $rule['go'] ) {
				$settings[ $rule['area'] ] = ( $settings[ $rule['area'] ] ?? 0 ) + 1;
			} elseif ( '' !== $rule['kind'] ) {
				$left[ $rule['area'] ][ $rule['kind'] ][ $row['option_name'] ] = 1;
			}
		}
		$tables = array();
		foreach ( self::discover_tables() as $t ) {
			$bare = substr( $t, strlen( $wpdb->prefix ) );
			$n    = self::going( $bare );
			$some = ZDZ_Company_Data::of_table( 'rows', $bare ) || ZDZ_Company_Data::of_table( 'belongs', $bare );
			$all  = ! $some ? $n : (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table this database itself listed, held to this site's prefix and the platform's own names (discover_tables())
			try {
				/**
				 * An app whose table holds rows that count nowhere (a test of a Privacy View account) says how many of these
				 * there are without them. It is handed them all, whatever a list has left out by itself.
				 */
				$n = min( $n, (int) apply_filters( 'zdz_export_table_count', $all, $bare ) );
			} catch ( RuntimeException $e ) {
				unset( $e ); // the app could not tell just now: the page counts a few too many, and no file is made while it cannot
			}
			$tables[ $bare ] = max( 0, $n );
		}
		$users  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		$attach = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
		$cpts = array();
		foreach ( get_post_types( array( '_builtin' => false ), 'names' ) as $pt ) {
			if ( 'attachment' === $pt || ! self::post_rule( $pt )['go'] ) {
				continue;
			}
			$cpts[ $pt ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft'", $pt ) );
		}
		$taxes = array();
		foreach ( get_taxonomies( array( '_builtin' => false ), 'names' ) as $tx ) {
			if ( ! self::is_zorderz_object( $tx ) ) {
				continue;
			}
			$c            = wp_count_terms( array( 'taxonomy' => $tx, 'hide_empty' => false ) );
			$taxes[ $tx ] = is_wp_error( $c ) ? 0 : (int) $c;
		}
		$own = array();
		foreach ( array_keys( self::folder_files() ) as $rel ) {
			$area         = substr( $rel, 0, (int) strpos( $rel, '/' ) );
			$own[ $area ] = ( $own[ $area ] ?? 0 ) + 1;
		}
		$media       = count( self::attachment_files() );
		$wp_settings = 0;
		foreach ( self::portable_wp_settings() as $name ) {
			if ( null !== get_option( $name, null ) ) {
				$wp_settings++;
			}
		}
		return array( 'options' => array_sum( $settings ), 'settings' => $settings, 'wp_settings' => $wp_settings, 'tables' => $tables, 'users' => $users, 'attachments' => $attach, 'media_files' => $media, 'files' => $own, 'post_types' => $cpts, 'taxonomies' => $taxes, 'left' => $left );
	}

	/**
	 * Counts as the page shows them, one line an area: area => [ rows, settings, files ]. Areas in the order of their lists.
	 *
	 * @param array $c What manifest_counts() or import_bundle() gave: tables, post_types, taxonomies, settings, files.
	 */
	private static function by_area( array $c ): array {
		$out = array();
		$add = static function ( string $area, string $what, int $n ) use ( &$out ) {
			$out[ $area ]          = $out[ $area ] ?? array( 'rows' => 0, 'settings' => 0, 'files' => 0 );
			$out[ $area ][ $what ] += $n;
		};
		foreach ( array( 'tables', 'post_types', 'taxonomies' ) as $kind ) {
			foreach ( (array) ( $c[ $kind ] ?? array() ) as $name => $n ) {
				$add( ZDZ_Company_Data::area_of( (string) $name ), 'rows', (int) $n );
			}
		}
		foreach ( array( 'settings', 'files' ) as $kind ) {
			foreach ( (array) ( $c[ $kind ] ?? array() ) as $area => $n ) {
				$add( (string) $area, $kind, (int) $n );
			}
		}
		$order = array_flip( array_keys( ZDZ_Company_Data::areas() ) );
		uksort( $out, static function ( $a, $b ) use ( $order ) { return ( $order[ $a ] ?? 999 ) <=> ( $order[ $b ] ?? 999 ); } );
		return $out;
	}

	/* ---------------------------------------------------------------------- */
	/* Import                                                                  */
	/* ---------------------------------------------------------------------- */

	/** A zip bundle begins with the local-file-header magic, or has a .zip name. */
	private static function is_zip( string $tmp, string $orig ): bool {
		if ( preg_match( '/\.zip$/i', $orig ) ) {
			return true;
		}
		$sig = '';
		$fh  = @fopen( $tmp, 'rb' );
		if ( $fh ) {
			$sig = (string) fread( $fh, 4 );
			fclose( $fh );
		}
		return "PK\x03\x04" === $sig;
	}

	/**
	 * True if a bundle-relative uploads path is safe to write under wp-content/uploads:
	 * non-empty, no '..' path segment, and not absolute or a drive path. PURE (no WordPress
	 * calls) so it is unit-testable in isolation, and public so the test suite can pin it.
	 * The executable-type rejection (wp_check_filetype) is applied separately by the caller;
	 * BOTH guards must survive every change to the extraction loop (see the security audit).
	 *
	 * @param string $rel Path relative to the uploads base.
	 * @return bool
	 */
	public static function is_safe_upload_relpath( string $rel ): bool {
		$rel = str_replace( '\\', '/', $rel );
		if ( '' === $rel ) {
			return false;
		}
		if ( in_array( '..', explode( '/', $rel ), true ) ) {
			return false;
		}
		if ( preg_match( '#^([A-Za-z]:)?/#', $rel ) ) {
			return false;
		}
		return true;
	}

	/** Write every uploads/* entry from the zip into wp-content/uploads. Returns the file count. */
	private static function extract_uploads( ZipArchive $zip ): int {
		$up   = wp_get_upload_dir();
		$base = trailingslashit( $up['basedir'] );
		$n    = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( 0 !== strpos( $name, 'uploads/' ) || '/' === substr( $name, -1 ) ) {
				continue;
			}
			$rel = str_replace( '\\', '/', substr( $name, strlen( 'uploads/' ) ) );
			// Reject empty, path-traversal segments, and absolute/drive paths: only ever write
			// under uploads. Logic is in the pure, unit-tested is_safe_upload_relpath() helper.
			if ( ! self::is_safe_upload_relpath( $rel ) ) {
				continue;
			}
			// Only write file types WordPress itself permits as uploads, never executables
			// (.php/.phtml/.phar) or .htaccess, so a crafted zip cannot drop a webshell.
			$ft = wp_check_filetype( $rel );
			if ( empty( $ft['ext'] ) || empty( $ft['type'] ) ) {
				continue;
			}
			if ( self::unpack( $zip, $i, $base . $rel ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** Write one entry of the zip to $dest, a piece at a time (a film does not fit into memory). */
	private static function unpack( ZipArchive $zip, int $i, string $dest ): bool {
		wp_mkdir_p( dirname( $dest ) );
		$in = $zip->getStream( (string) $zip->getNameIndex( $i ) );
		if ( ! $in ) {
			return false;
		}
		$out = @fopen( $dest, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- a folder that cannot be written is counted, not a warning on the page
		$ok  = $out && false !== stream_copy_to_stream( $in, $out );
		if ( $out ) {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the file just written
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the zip's own stream
		return $ok;
	}

	/**
	 * The files of the apps' own folders (files/<area>/<folder>/...), each into that app's folder on THIS site. Only names an
	 * app's list allows there. Files of an app that is not here are counted, not written.
	 *
	 * @return array{0:array<string,int>,1:array<string,int>} [ area => written, area => left in the file ]
	 */
	private static function extract_folders( ZipArchive $zip, bool $dry ): array {
		$in    = array();
		$left  = array();
		$known = ZDZ_Company_Data::folders();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = str_replace( '\\', '/', (string) $zip->getNameIndex( $i ) );
			if ( ! preg_match( '#^files/([a-z0-9-]+)/([a-z0-9-]+)/(.+[^/])$#', $name, $m ) ) {
				continue;
			}
			$f = $known[ $m[1] . '/' . $m[2] ] ?? null;
			if ( null === $f || ! self::is_folder_file( $m[3], $f['types'] ) ) {
				$left[ $m[1] ] = ( $left[ $m[1] ] ?? 0 ) + 1;
				continue;
			}
			if ( ! $dry ) {
				if ( ! is_dir( $f['dir'] ) && wp_mkdir_p( $f['dir'] ) ) {
					// The app shuts its folder when it first writes there; until then these two do.
					@file_put_contents( $f['dir'] . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged -- the same two files every app writes into its own folder
					@file_put_contents( $f['dir'] . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged -- as above
				}
				if ( ! self::unpack( $zip, $i, $f['dir'] . '/' . $m[3] ) ) {
					$left[ $m[1] ] = ( $left[ $m[1] ] ?? 0 ) + 1;
					continue;
				}
			}
			$in[ $m[1] ] = ( $in[ $m[1] ] ?? 0 ) + 1;
		}
		return array( $in, $left );
	}

	/** Count uploads/* file entries in the zip (for the dry-run preview). */
	private static function count_upload_entries( ZipArchive $zip ): int {
		$n = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( 0 === strpos( $name, 'uploads/' ) && '/' !== substr( $name, -1 ) ) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Open a file made by an export: the bundle, with the rows of every table ready to be read one at a time.
	 *
	 * @return array|string The bundle, or a sentence that says what is wrong with the file.
	 */
	private static function open_bundle( string $path, bool $zipped ) {
		$json = '';
		$rows = array();
		if ( $zipped ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				return __( 'This file is a .zip, and PHP on this server cannot open one. Ask your host to switch on PHP\'s zip extension.', 'zorderz' );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return __( 'The .zip could not be opened. Was it downloaded to the end?', 'zorderz' );
			}
			$json = (string) $zip->getFromName( 'zorderz-data.json' );
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				if ( preg_match( '#^tables/([A-Za-z0-9_]+)\.jsonl$#', (string) $zip->getNameIndex( $i ), $m ) ) {
					$rows[ $m[1] ] = self::zip_rows( $path, $m[0] );
				}
			}
			$zip->close();
		} else {
			$json = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$bundle = json_decode( $json, true );
		if ( ! is_array( $bundle ) || empty( $bundle['zorderz_data_bundle'] ) ) {
			return __( 'This is not a Company Data file.', 'zorderz' );
		}
		if ( (int) ( $bundle['zorderz_data_bundle']['format_version'] ?? 1 ) > self::FORMAT_VERSION ) {
			return __( 'This file was made by a newer version of Zorderz. Bring this site up to date first.', 'zorderz' );
		}
		$bundle['tables'] = $rows + ( isset( $bundle['tables'] ) && is_array( $bundle['tables'] ) ? $bundle['tables'] : array() );
		return $bundle;
	}

	/** The rows of one table in the zip, one at a time; null for a line that is damaged. */
	private static function zip_rows( string $path, string $entry ): Generator {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return;
		}
		$in = $zip->getStream( $entry );
		if ( $in ) {
			while ( false !== ( $line = fgets( $in ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- one row a line
				$row = json_decode( $line, true );
				yield is_array( $row ) ? $row : null;
			}
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the zip's own stream
		}
		$zip->close();
	}

	/* ── addresses ─────────────────────────────────────────────────────────── */

	/**
	 * Where the old site kept its files => where this one does: [ old address or folder => new ], longest first. A file of
	 * an earlier version says only what its site was called; its uploads were where WordPress puts them.
	 */
	private static function moves( array $head ): array {
		$up  = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : array();
		$url = rtrim( (string) ( $up['baseurl'] ?? '' ), '/' );
		$dir = rtrim( str_replace( '\\', '/', (string) ( $up['basedir'] ?? '' ) ), '/' );
		$out = array();
		$old = is_string( $head['uploads_url'] ?? null ) ? rtrim( $head['uploads_url'], '/' ) : '';
		if ( '' === $old && ! empty( $head['source_url'] ) && is_string( $head['source_url'] ) ) {
			$old = rtrim( $head['source_url'], '/' ) . '/wp-content/uploads';
		}
		if ( '' !== $url && preg_match( '#^https?://[^/\s]+/.+#i', $old ) ) {
			$bare = (string) preg_replace( '#^https?:#i', '', $old );
			foreach ( array( 'https:', 'http:' ) as $scheme ) {
				$out[ $scheme . $bare ] = $url;
			}
		}
		$dirs = array( 'uploads' => is_string( $head['uploads_dir'] ?? null ) ? $head['uploads_dir'] : '' );
		$here = array( 'uploads' => $dir );
		foreach ( ZDZ_Company_Data::folders() as $key => $f ) {
			$here[ $key ] = $f['dir'];
			$dirs[ $key ] = is_string( $head['folders'][ $key ] ?? null ) ? $head['folders'][ $key ] : '';
		}
		foreach ( $dirs as $key => $was ) {
			$was = rtrim( str_replace( '\\', '/', $was ), '/' );
			// A whole folder of a server: "/", "/var" or "C:/" would be no place for uploads, and too common in a text.
			if ( substr_count( $was, '/' ) >= 2 && strlen( $was ) > 8 && '' !== $here[ $key ] ) {
				$out[ $was ] = $here[ $key ];
			}
		}
		$out = array_filter( $out, static function ( $new, $was ) { return $new !== $was; }, ARRAY_FILTER_USE_BOTH );
		uksort( $out, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		return $out;
	}

	/**
	 * The old site's own address => this one's, for the notices people already have: pressing one opens an app here, not on
	 * the site they left. Nothing else is changed by it: in a text somebody wrote, an address is what they meant.
	 */
	private static function page_move( array $head ): array {
		$was = is_string( $head['source_url'] ?? null ) ? rtrim( $head['source_url'], '/' ) : '';
		$new = rtrim( home_url(), '/' );
		return preg_match( '#^https?://[^/\s]+#i', $was ) && $was !== $new ? array( $was => $new ) : array();
	}

	/** A value with every address of the old site's files changed to this site's. */
	private static function moved( $v, array $moves ) {
		if ( ! $moves ) {
			return $v;
		}
		return self::walk( $v, static function ( $text ) use ( $moves ) {
			$text = (string) $text;
			if ( ! isset( $text[9] ) || ( false === strpos( $text, '/' ) ) ) {
				return $text;
			}
			foreach ( $moves as $was => $new ) {
				$text = str_replace( $was . '/', $new . '/', $text );
				$text = str_replace( str_replace( '/', '\/', $was . '/' ), str_replace( '/', '\/', $new . '/' ), $text );
			}
			return $text;
		} );
	}

	/* ── writing it in ─────────────────────────────────────────────────────── */

	/**
	 * Restore a bundle. Returns a result manifest (restored counts) so the import
	 * can be scored against the export. Idempotent: REPLACE by primary key.
	 *
	 * @param array $bundle Decoded bundle; the rows of a table may come as a list or one at a time.
	 * @param array $opts   ['dry_run' => bool]
	 */
	public static function import_bundle( array $bundle, array $opts = array() ): array {
		global $wpdb;
		$dry  = ! empty( $opts['dry_run'] );
		$head = is_array( $bundle['zorderz_data_bundle'] ?? null ) ? $bundle['zorderz_data_bundle'] : array();
		$res  = array(
			'dry_run'     => $dry,
			'options'     => 0,
			'settings'    => array(),
			'wp_settings' => 0,
			'tables'      => array(),
			'users'       => 0,
			'attachments' => 0,
			'post_types'  => array(),
			'taxonomies'  => array(),
			'skipped'     => array(),
			'errors'      => array(),
			'missing'     => array(), // table => rows that this site has no table for
			'lost'        => array(), // table => rows that came without what they are found by, or damaged
			'taken'       => array(), // kind of record => how many have a number that something else on this site has
			'short'       => array(), // table => rows the file should hold and does not
			'refused'     => 0,       // values another site locked with its own key
			'kept'        => array(), // settings this site already has and keeps
			'left'        => is_array( $bundle['left'] ?? null ) ? $bundle['left'] : array(),
			// A setup file (prices and settings to start with) comes from no site: nothing was left behind anywhere.
			'setup'       => self::is_setup_file( $bundle, $head ),
			'older'       => (int) ( $head['format_version'] ?? 1 ) < 2,
			'from_version' => is_scalar( $head['zorderz_version'] ?? null ) ? (string) $head['zorderz_version'] : '', // of the site it comes from
		);
		self::$seen = array( 'sealed' => 0, 'keys' => 0, 'left' => array(), 'files' => array() );
		$moves      = self::moves( $head );

		// Options. Restricted to Zorderz-owned names (the same rule the export uses), so a
		// crafted bundle cannot set core options like siteurl, home, or default_role here.
		// Portable WordPress-core settings travel in their own allowlisted section below.
		if ( ! empty( $bundle['options'] ) && is_array( $bundle['options'] ) ) {
			$quiet = array_flip( array_filter( (array) ( $bundle['not_autoloaded'] ?? array() ), 'is_string' ) );
			foreach ( $bundle['options'] as $name => $value ) {
				$name = (string) $name;
				$rule = self::option_rule( $name );
				if ( ! $rule['go'] ) {
					$why              = ! self::is_zorderz_option( $name ) ? 'not a Zorderz option' : ( 'key' === $rule['kind'] ? 'secret' : 'install state, not portable' );
					$res['skipped'][] = "option:{$name} ({$why})";
					continue;
				}
				if ( in_array( $name, self::DOORS, true ) && self::runs_already( $name ) ) {
					$res['skipped'][] = "option:{$name} (who gets in is decided on this site)";
					continue;
				}
				$was   = self::$seen['sealed'];
				$hit   = false;
				$value = self::walk( self::redact_secret_values( $value, $hit ), array( __CLASS__, 'clean_setting' ) );
				if ( '' === $value && self::$seen['sealed'] > $was ) {
					$res['skipped'][] = "option:{$name} (locked with another site's key)";
					continue;
				}
				$parts = ZDZ_Company_Data::parts( $name );
				if ( $parts ) {
					if ( null !== get_option( $name, null ) ) {
						$res['kept'][] = $name; // this site has its own, and what it locked opens only with that
						continue;
					}
					$value = is_array( $value ) ? array_merge( $value, array_intersect_key( $parts, $value ) ) : $value;
				}
				if ( 'zdz_business_profile' === $name && is_array( $value ) ) {
					$value = self::portable_logo_urls( $value, self::uploads_base_url(), 'in' );
				}
				if ( ! $dry ) {
					$value = self::moved( $value, $moves );
					if ( isset( $quiet[ $name ] ) ) {
						update_option( $name, $value, false );
					} else {
						update_option( $name, $value );
					}
				}
				$res['options']++;
				$res['settings'][ $rule['area'] ] = ( $res['settings'][ $rule['area'] ] ?? 0 ) + 1;
			}
		}

		// Portable WordPress settings (title, tagline, timezone, permalinks, ...).
		// Only allowlisted names are applied, so an uploaded bundle cannot set siteurl/home.
		if ( ! empty( $bundle['wp_settings'] ) && is_array( $bundle['wp_settings'] ) ) {
			$allow = array_flip( self::portable_wp_settings() );
			foreach ( $bundle['wp_settings'] as $name => $value ) {
				if ( ! isset( $allow[ $name ] ) ) {
					$res['skipped'][] = "wp_setting:{$name} (not portable)";
					continue;
				}
				if ( ! $dry ) {
					update_option( $name, $value );
				}
				$res['wp_settings']++;
			}
			// Make the permalink change take effect now, so pretty URLs work without a
			// manual visit to Settings > Permalinks. The in-memory structure was loaded at
			// request start (the fresh install's default), so set it before flushing or the
			// rules regenerate for the old structure and every pretty URL 404s.
			if ( ! $dry && array_key_exists( 'permalink_structure', $bundle['wp_settings'] ) && isset( $GLOBALS['wp_rewrite'] ) ) {
				$GLOBALS['wp_rewrite']->set_permalink_structure( (string) $bundle['wp_settings']['permalink_structure'] );
				flush_rewrite_rules( false );
			}
		}

		// Attachments (posts + meta), preserving ids.
		if ( ! empty( $bundle['attachments'] ) && is_array( $bundle['attachments'] ) ) {
			$post_cols = self::columns_for( $wpdb->posts );
			foreach ( $bundle['attachments'] as $att ) {
				if ( empty( $att['ID'] ) ) {
					continue;
				}
				$meta = self::attachment_meta( isset( $att['meta'] ) ? (array) $att['meta'] : array() );
				unset( $att['meta'] );
				if ( null === $meta ) {
					$res['skipped'][] = 'attachment ' . (int) $att['ID'] . ' (its file is no upload)';
					continue;
				}
				$att['post_type'] = 'attachment';
				$row = array_intersect_key( $att, array_flip( $post_cols ) );
				if ( ! self::has_room( (int) $att['ID'], 'attachment', $dry, $res ) ) {
					continue;
				}
				if ( ! $dry ) {
					$wpdb->replace( $wpdb->posts, self::moved( $row, $moves ) );
					$id = (int) $att['ID'];
					foreach ( $meta as $mk => $mv ) {
						if ( '' !== $mv && null !== $mv ) {
							update_post_meta( $id, $mk, wp_slash( self::moved( $mv, $moves ) ) );
						}
					}
				}
				$res['attachments']++;
			}
		}

		// Custom tables: the same rule as on the way out, ids preserved via REPLACE.
		if ( ! empty( $bundle['tables'] ) && is_array( $bundle['tables'] ) ) {
			$here = array_flip( (array) $wpdb->get_col( 'SHOW TABLES' ) );
			foreach ( $bundle['tables'] as $bare => $rows ) {
				$bare = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $bare ); // defensive: table name from an uploaded file
				if ( '' === $bare || ! is_iterable( $rows ) ) {
					continue;
				}
				if ( ! self::is_importable_table( $bare ) ) {
					$res['skipped'][] = "table:{$bare} (not a Zorderz table, or one that stays)";
					continue;
				}
				self::import_rows( $bare, $rows, $dry, 'zdz_notifications' === $bare ? $moves + self::page_move( $head ) : $moves, isset( $here[ $wpdb->prefix . $bare ] ), (int) ( $bundle['manifest']['tables'][ $bare ] ?? 0 ), $res );
			}
		}

		// Users, preserving ids (keeps every user-id foreign key valid on a fresh install).
		if ( ! empty( $bundle['users'] ) && is_array( $bundle['users'] ) ) {
			$user_cols = self::columns_for( $wpdb->users );
			foreach ( $bundle['users'] as $u ) {
				$roles = isset( $u['roles'] ) ? (array) $u['roles'] : array();
				$meta  = isset( $u['meta'] ) ? (array) $u['meta'] : array();
				$core  = array_intersect_key( $u, array_flip( $user_cols ) );
				if ( empty( $core['ID'] ) || empty( $core['user_login'] ) ) {
					continue;
				}
				$core['user_activation_key'] = ''; // a link to reset a password belongs to the site that sent it
				if ( ! $dry ) {
					// Never write an empty password (which would lock the account out).
					// Keep the existing hash if the row already exists (protects the
					// admin running the import), else set a strong random one to reset.
					if ( empty( $core['user_pass'] ) ) {
						$existing = $wpdb->get_var( $wpdb->prepare( "SELECT user_pass FROM {$wpdb->users} WHERE ID = %d", (int) $core['ID'] ) );
						$core['user_pass'] = $existing ? $existing : wp_hash_password( wp_generate_password( 24, true, true ) );
					}
					$ok = $wpdb->replace( $wpdb->users, $core );
					if ( false === $ok ) {
						$res['errors'][] = 'user ' . $u['user_login'] . ': ' . $wpdb->last_error;
						continue;
					}
					$id = (int) $core['ID'];
					clean_user_cache( $id ); // REPLACE bypassed the object cache; drop the stale entry (e.g. the admin we just overwrote)
					foreach ( $meta as $mk => $vals ) {
						if ( ! self::meta_rule( 'people', (string) $mk )['go'] ) {
							continue;
						}
						delete_user_meta( $id, $mk );
						foreach ( self::meta_in( (array) $vals, $moves ) as $v ) {
							add_user_meta( $id, $mk, $v );
						}
					}
					// Re-apply roles through the API so capabilities meta is correct for this prefix.
					$user = new WP_User( $id );
					$user->set_role( '' );
					foreach ( $roles as $r ) {
						$user->add_role( $r );
					}
					clean_user_cache( $id );
				}
				$res['users']++;
			}
		}

		// Custom post types (posts + postmeta), preserving ids into the fresh install.
		if ( ! empty( $bundle['post_types'] ) && is_array( $bundle['post_types'] ) ) {
			$post_cols = self::columns_for( $wpdb->posts );
			foreach ( $bundle['post_types'] as $pt => $rows ) {
				$pt = (string) $pt;
				// Only Zorderz-owned post types, mirroring the export rule; a bundle cannot
				// REPLACE pages, posts or another plugin's records by id.
				if ( ! self::post_rule( $pt )['go'] ) {
					$res['skipped'][] = "post_type:{$pt} (not a Zorderz post type, or one that stays)";
					continue;
				}
				$n = 0;
				foreach ( (array) $rows as $row ) {
					$meta = isset( $row['meta'] ) ? (array) $row['meta'] : array();
					unset( $row['meta'] );
					$core = array_intersect_key( (array) $row, array_flip( $post_cols ) );
					if ( empty( $core['ID'] ) ) {
						continue;
					}
					$core['post_type'] = $pt; // the section name is authoritative, never the row
					foreach ( array( 'post_date' => 'post_modified', 'post_date_gmt' => 'post_modified_gmt' ) as $made => $changed ) {
						if ( empty( $core[ $changed ] ) && ! empty( $core[ $made ] ) ) {
							$core[ $changed ] = $core[ $made ]; // earlier versions left out when a record was last changed
						}
					}
					foreach ( ZDZ_Company_Data::takes( $pt ) as $key => $x ) {
						$meta += array( $key => array( $x[1] ?? '' ) );
					}
					if ( ! self::has_room( (int) $core['ID'], (string) $pt, $dry, $res ) ) {
						continue;
					}
					if ( ! $dry ) {
						$ok = $wpdb->replace( $wpdb->posts, self::moved( $core, $moves ) );
						if ( false === $ok ) {
							$res['errors'][] = "post in {$pt}: " . $wpdb->last_error;
							continue;
						}
						$id = (int) $core['ID'];
						foreach ( self::moved_records( $meta, $moves ) as $mk => $vals ) {
							if ( ! self::meta_rule( 'records', (string) $mk )['go'] ) {
								continue;
							}
							delete_post_meta( $id, $mk );
							foreach ( self::meta_in( (array) $vals, array() ) as $v ) {
								add_post_meta( $id, $mk, $v );
							}
						}
					}
					$n++;
				}
				$res['post_types'][ $pt ] = $n;
			}
		}

		// Taxonomy terms + term meta, via the term API (safe on the shared terms tables).
		if ( ! empty( $bundle['taxonomies'] ) && is_array( $bundle['taxonomies'] ) ) {
			foreach ( $bundle['taxonomies'] as $tax => $terms ) {
				if ( ! self::is_zorderz_object( (string) $tax ) ) {
					$res['skipped'][] = "taxonomy:{$tax} (not a Zorderz taxonomy)";
					continue;
				}
				if ( ! taxonomy_exists( $tax ) ) {
					$res['skipped'][]       = "taxonomy:{$tax} (not registered on target)";
					$res['missing'][ $tax ] = count( (array) $terms );
					continue;
				}
				$n = 0;
				foreach ( (array) $terms as $t ) {
					if ( empty( $t['slug'] ) ) {
						continue;
					}
					if ( ! $dry ) {
						$existing = get_term_by( 'slug', $t['slug'], $tax );
						$words    = wp_slash( array( 'name' => (string) $t['name'], 'description' => (string) ( isset( $t['description'] ) ? $t['description'] : '' ) ) );
						if ( $existing ) {
							$term_id = (int) $existing->term_id;
							wp_update_term( $term_id, $tax, $words );
						} else {
							$ins = wp_insert_term( $words['name'], $tax, array( 'slug' => (string) $t['slug'], 'description' => $words['description'] ) );
							if ( is_wp_error( $ins ) ) {
								$res['errors'][] = "term {$t['slug']}: " . $ins->get_error_message();
								continue;
							}
							$term_id = (int) $ins['term_id'];
						}
						foreach ( (array) ( isset( $t['meta'] ) ? $t['meta'] : array() ) as $mk => $vals ) {
							if ( ! self::meta_rule( 'records', (string) $mk )['go'] ) {
								continue;
							}
							delete_term_meta( $term_id, $mk );
							foreach ( self::meta_in( (array) $vals, $moves ) as $v ) {
								add_term_meta( $term_id, $mk, $v );
							}
						}
					}
					$n++;
				}
				$res['taxonomies'][ $tax ] = $n;
			}
		}

		$res['refused'] = (int) self::$seen['sealed'];
		if ( ! $dry ) {
			self::forget_the_old();
			/** The company's data is in. What a part of the platform sets up once for the records it finds, it does again. */
			do_action( 'zdz_company_data_imported', $res );
		}
		return $res;
	}

	/** Meta values ready for WordPress, which takes one layer of backslashes off everything it is handed. */
	private static function meta_in( array $vals, array $moves ): array {
		$out = array();
		foreach ( $vals as $v ) {
			$hit   = false;
			$out[] = wp_slash( self::moved( self::walk( self::redact_secret_values( $v, $hit ), array( __CLASS__, 'clean_setting' ) ), $moves ) );
		}
		return $out;
	}

	/** A post's meta with the old site's addresses changed; a mark that is the SHA-256 of a text it was changed in is made again, if it was right before. */
	private static function moved_records( array $meta, array $moves ): array {
		if ( ! $moves ) {
			return $meta;
		}
		$out = array();
		foreach ( $meta as $k => $vals ) {
			$out[ $k ] = self::moved( $vals, $moves );
		}
		foreach ( ZDZ_Company_Data::marks() as $mark => $of ) {
			$was = $meta[ $of ][0] ?? null;
			$now = $out[ $of ][0] ?? null;
			if ( is_string( $was ) && is_string( $now ) && $was !== $now && isset( $meta[ $mark ][0] ) && is_string( $meta[ $mark ][0] )
				&& hash_equals( hash( 'sha256', $was ), $meta[ $mark ][0] ) ) {
				$out[ $mark ] = array( hash( 'sha256', $now ) );
			}
		}
		return $out;
	}

	/**
	 * What a file may say of an attachment: WordPress' own three values and a Zorderz app's marks. Null when the file it
	 * names could not have been uploaded here: such a path would let a crafted bundle read or delete another file.
	 */
	private static function attachment_meta( array $meta ): ?array {
		$file = $meta['_wp_attached_file'] ?? '';
		$ok   = static function ( $rel ): bool {
			if ( ! is_string( $rel ) || ! ZDZ_Data_Portability::is_safe_upload_relpath( $rel ) ) {
				return false;
			}
			$ft = wp_check_filetype( $rel );
			return ! empty( $ft['ext'] ) && ! empty( $ft['type'] );
		};
		if ( '' !== $file && ! $ok( $file ) ) {
			return null;
		}
		$out = array();
		foreach ( $meta as $k => $v ) {
			$k = (string) $k;
			if ( ! in_array( $k, array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' ), true )
				&& ( '' === ZDZ_Company_Data::area_of( $k ) || ! self::meta_rule( 'records', $k )['go'] ) ) {
				continue;
			}
			if ( '_wp_attachment_metadata' === $k && is_array( $v ) ) {
				if ( isset( $v['file'] ) && ! $ok( $v['file'] ) ) {
					return null;
				}
				foreach ( is_array( $v['sizes'] ?? null ) ? $v['sizes'] : array() as $size => $s ) {
					if ( ! is_array( $s ) || ( isset( $s['file'] ) && ( ! $ok( $s['file'] ) || basename( (string) $s['file'] ) !== $s['file'] ) ) ) {
						unset( $v['sizes'][ $size ] );
					}
				}
				if ( isset( $v['original_image'] ) && ( ! $ok( $v['original_image'] ) || basename( (string) $v['original_image'] ) !== $v['original_image'] ) ) {
					unset( $v['original_image'] );
				}
			}
			$out[ $k ] = $v;
		}
		return $out;
	}

	/** The columns no two rows may share, alone or together: what a row is found by. */
	private static function unique_columns( string $table ): array {
		global $wpdb;
		$out  = array();
		$name = str_replace( '`', '', $table );
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM `{$name}`", ARRAY_A ) as $i ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $name is a table of this site ($wpdb->prefix plus letters, digits and underscores)
			if ( isset( $i['Column_name'], $i['Non_unique'] ) && 0 === (int) $i['Non_unique'] ) {
				$out[ $i['Column_name'] ] = true;
			}
		}
		return $out;
	}

	/** Write rows of one shape in one statement, or, when the database refuses that, one at a time. How many it refused. */
	private static function put_rows( string $table, array $rows, array &$res ): int {
		global $wpdb;
		if ( count( $rows ) > 1 ) {
			$lines = array();
			$args  = array();
			foreach ( $rows as $r ) {
				$cells = array();
				foreach ( $r as $v ) {
					$cells[] = null === $v ? 'NULL' : '%s';
					if ( null !== $v ) {
						$args[] = $v;
					}
				}
				$lines[] = '(' . implode( ', ', $cells ) . ')';
			}
			$sql = "REPLACE INTO `{$table}` (`" . implode( '`, `', array_keys( $rows[0] ) ) . '`) VALUES ' . implode( ', ', $lines );
			if ( false !== $wpdb->query( $args ? $wpdb->prepare( $sql, $args ) : $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table and columns this site's database named; every value goes through a placeholder
				return 0;
			}
		}
		$wrong = 0;
		foreach ( $rows as $r ) {
			if ( false === $wpdb->replace( $table, $r ) && ! $wrong++ ) {
				$res['errors'][ $table ] = $table . ': ' . $wpdb->last_error;
			}
		}
		return $wrong;
	}

	/** One table's rows, written in. Everything that could not be is counted in $res under why. */
	private static function import_rows( string $bare, $rows, bool $dry, array $moves, bool $here, int $told, array &$res ): void {
		global $wpdb;
		$full = $wpdb->prefix . $bare;
		$make = ZDZ_Company_Data::of_table( 'make', $bare );
		if ( ! $here && ! $dry && is_callable( $make ) ) {
			try {
				call_user_func( $make ); // the app makes this table when it is first used: now
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz: the table ' . $bare . ' could not be made for the import: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- shown to the administrator as rows without a table; the reason belongs in the log
			}
			$here = in_array( $full, (array) $wpdb->get_col( 'SHOW TABLES' ), true );
		}
		$will = $here || ( $dry && is_callable( $make ) );
		$cols = $here ? self::columns( $full ) : array();
		if ( ! $will || ( $here && ! $cols ) ) {
			$n = 0;
			foreach ( $rows as $x ) {
				++$n;
			}
			$res['skipped'][] = "table:{$bare} (not present on target)";
			if ( $n ) {
				$res['missing'][ $bare ] = $n;
			}
			return;
		}
		$one   = $here ? self::unique_columns( $full ) : array();
		$only  = ZDZ_Company_Data::of_table( 'rows', $bare );
		$as_is = ZDZ_Company_Data::as_is( $bare );
		$older = $res['older'] ? ZDZ_Company_Data::of_table( 'older', $bare ) : null;
		$names = (array) ZDZ_Company_Data::of_table( 'renamed', $bare );
		$empty = array();
		foreach ( $cols as $c => $f ) {
			$empty[ $c ] = ZDZ_Company_Data::column( $bare, (string) $c ) || ( self::is_secret_column( (string) $c ) && ! ZDZ_Company_Data::named( $bare . '.' . $c ) );
		}
		$n     = 0;
		$read  = 0;
		$lost  = 0;
		$wrong = 0;
		$begun = false;
		$batch = array();
		$size  = 0;
		foreach ( $rows as $row ) {
			++$read;
			foreach ( is_array( $row ) ? $names : array() as $c => $was ) {
				if ( ! isset( $row[ $c ] ) && isset( $row[ $was ] ) ) {
					$row[ $c ] = $row[ $was ];
				}
			}
			$clean = is_array( $row ) ? ( $cols ? array_intersect_key( $row, $cols ) : $row ) : array();
			if ( ! $clean ) {
				++$lost;
				continue;
			}
			if ( $only && isset( $clean[ $only[0] ] ) && ! in_array( (string) $clean[ $only[0] ], $only[1], true ) ) {
				continue; // a row this site's own export would not have let go
			}
			foreach ( $cols ? $clean : array() as $c => $v ) {
				if ( is_array( $v ) || ( is_string( $v ) && isset( $v[23] ) && ZDZ_Company_Data::sealed( $v ) ) ) {
					self::count_sealed();
					$clean[ $c ] = self::nothing( $cols[ $c ] );
				} elseif ( $empty[ $c ] ) {
					$clean[ $c ] = self::nothing( $cols[ $c ] );
				} elseif ( null === $v && ! $cols[ $c ]['null'] ) {
					// Earlier versions emptied columns whose name looked like a key's. What a row is found by cannot be made
					// up: two such rows would replace one another.
					if ( isset( $one[ $c ] ) ) {
						++$lost;
						continue 2;
					}
					if ( null !== $cols[ $c ]['default'] ) {
						unset( $clean[ $c ] );
					} else {
						$clean[ $c ] = self::nothing( $cols[ $c ] );
					}
				} elseif ( is_string( $v ) && ! $as_is && ! $dry ) {
					$clean[ $c ] = self::moved( $v, $moves );
				}
			}
			if ( is_callable( $older ) ) {
				$clean = (array) call_user_func( $older, $clean );
			}
			if ( ! $dry ) {
				if ( ! $begun ) {
					$begun  = true;
					$before = ZDZ_Company_Data::of_table( 'before', $bare );
					if ( is_callable( $before ) ) {
						call_user_func( $before );
					}
				}
				// Rows of one shape are written together: a statement and a commit for each of a hundred thousand rows takes a
				// server longer than most let a page run.
				if ( $batch && ( count( $batch ) >= self::BATCH || $size > 400000 || array_keys( $batch[0] ) !== array_keys( $clean ) ) ) {
					$wrong += self::put_rows( $full, $batch, $res );
					$batch  = array();
					$size   = 0;
				}
				$batch[] = $clean;
				$size   += strlen( implode( '', array_map( 'strval', $clean ) ) );
			}
			$n++;
		}
		if ( $batch ) {
			$wrong += self::put_rows( $full, $batch, $res );
		}
		$n -= $wrong;
		$res['tables'][ $bare ] = $n;
		if ( $lost + $wrong ) {
			$res['lost'][ $bare ] = $lost + $wrong;
		}
		if ( $told > $read ) {
			$res['short'][ $bare ] = $told - $read;
		}
		if ( $begun ) {
			foreach ( (array) ZDZ_Company_Data::of_table( 'again', $bare ) as $name ) {
				delete_option( (string) $name );
			}
		}
	}

	/** After an import: what this site remembered for a moment about the records it had before is forgotten. */
	private static function forget_the_old(): void {
		global $wpdb;
		$like = array();
		foreach ( self::area_prefixes() as $p ) {
			foreach ( array( '_transient_', '_transient_timeout_' ) as $t ) {
				$like[] = $wpdb->esc_like( $t . $p ) . '%';
			}
		}
		foreach ( array_chunk( $like, 40 ) as $some ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE " . implode( ' OR option_name LIKE ', array_fill( 0, count( $some ), '%s' ) ), $some ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder for each beginning
		}
		wp_cache_flush();
	}

	/* ---------------------------------------------------------------------- */
	/* Admin UI (Tools -> Zorderz Data)                                        */
	/* ---------------------------------------------------------------------- */

	public static function admin_menu() {
		add_management_page(
			__( 'Zorderz Company Data', 'zorderz' ),
			__( 'Zorderz Data', 'zorderz' ),
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/** Keep a notice (and a result) for the page, and go back to it. */
	private static function back( array $notice, ?array $result = null ): void {
		$uid = get_current_user_id();
		if ( null !== $result ) {
			set_transient( 'zdz_dp_result_' . $uid, $result, 300 );
		}
		set_transient( 'zdz_dp_notice_' . $uid, $notice, 300 );
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::SLUG ) );
		exit;
	}

	public static function handle_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zdz_data_export' );
		@set_time_limit( 0 );
		@ini_set( 'memory_limit', '512M' );
		ignore_user_abort( true ); // a closed window must not leave the file lying on the server

		try {
			$made = self::make_file();
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz: the Company Data file was not made: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the administrator sees it too, on the page
			/* translators: %s: what went wrong, a sentence */
			self::back( array( 'type' => 'error', 'msg' => sprintf( __( 'No file was made. %s', 'zorderz' ), $e instanceof RuntimeException ? $e->getMessage() : __( 'Something went wrong on this server. Its error log says what.', 'zorderz' ) ) ) );
			return;
		}
		set_transient( 'zdz_dp_made_' . get_current_user_id(), $made['summary'], DAY_IN_SECONDS );
		// A download leaves the page as it is. The page watches for this and shows what is in the file.
		if ( ! headers_sent() ) {
			setcookie( 'zdz_dp_made', (string) $made['summary']['at'], array( 'expires' => time() + 600, 'path' => ADMIN_COOKIE_PATH, 'secure' => is_ssl(), 'httponly' => false, 'samesite' => 'Lax' ) );
		}
		while ( ob_get_level() > 0 && @ob_end_clean() ); // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile,WordPress.PHP.NoSilencedErrors.Discouraged -- the file must not be gathered in memory on its way out
		nocache_headers();
		header( 'Content-Type: ' . $made['type'] );
		header( 'Content-Disposition: attachment; filename="' . $made['name'] . '"' );
		header( 'Content-Length: ' . filesize( $made['path'] ) );
		readfile( $made['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		unlink( $made['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the temporary file make_file() made
		exit;
	}

	public static function handle_import() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zdz_data_import' );
		@set_time_limit( 0 );
		@ini_set( 'memory_limit', '512M' );

		$acting = get_current_user_id();
		$tmp    = isset( $_FILES['zdz_bundle']['tmp_name'] ) && is_string( $_FILES['zdz_bundle']['tmp_name'] ) ? $_FILES['zdz_bundle']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- PHP's own path of the upload; is_uploaded_file() vouches for it
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			/* translators: %s: a size, like "64 MB" */
			self::back( array( 'type' => 'error', 'msg' => sprintf( __( 'No file arrived. This server takes files up to %s.', 'zorderz' ), size_format( wp_max_upload_size() ) ) ) );
			return;
		}
		$orig = isset( $_FILES['zdz_bundle']['name'] ) ? sanitize_file_name( (string) wp_unslash( $_FILES['zdz_bundle']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_file_name() is the sanitizer
		$dry  = ! empty( $_POST['dry_run'] );

		list( $notice, $result ) = self::import_file( $tmp, self::is_zip( $tmp, $orig ), $dry );
		if ( null !== $result && ! $dry && $acting ) {
			// A real import may have replaced the acting admin's user row with the
			// imported owner, invalidating the current auth cookie. Re-issue it for
			// the same id so the session continues instead of bouncing the operator
			// to a login screen mid-migration.
			wp_set_auth_cookie( $acting, false, is_ssl() );
		}
		self::back( $notice, $result );
	}

	/**
	 * Read a file from disk into this site: its bundle, the uploads and the apps' own files.
	 *
	 * @param callable|null $prepare Called with the bundle before anything is written: the bundle to use, or a sentence.
	 * @return array{0:array,1:?array} [ notice, result or null ]
	 */
	private static function import_file( string $path, bool $zipped, bool $dry, ?callable $prepare = null ): array {
		$bundle = self::open_bundle( $path, $zipped );
		if ( is_array( $bundle ) && $prepare ) {
			$bundle = $prepare( $bundle );
		}
		if ( ! is_array( $bundle ) ) {
			return array( array( 'type' => 'error', 'msg' => $bundle ), null );
		}
		$media = 0;
		$own   = array( array(), array() );
		if ( $zipped ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $path ) ) {
				$media = $dry ? self::count_upload_entries( $zip ) : self::extract_uploads( $zip );
				$own   = self::extract_folders( $zip, $dry );
				$zip->close();
			}
		}
		$result                = self::import_bundle( $bundle, array( 'dry_run' => $dry ) );
		$result['media_files'] = $media;
		$result['files']       = $own[0];
		$result['files_left']  = $own[1];
		$notice                = array( 'type' => 'success', 'msg' => $dry ? __( 'This was a trial run. Nothing was written.', 'zorderz' ) : __( 'The data is in.', 'zorderz' ) );
		return array( $notice, $result );
	}

	/* ---------------------------------------------------------------------- */
	/* Bundled sample data (one-click "Load TestCo")                           */
	/* ---------------------------------------------------------------------- */

	/** Absolute path to the bundled TestCo sample-data seed, if this build ships one. */
	private static function sample_bundle_path(): string {
		return get_theme_file_path( 'sample-data/testco.zip' );
	}

	/** True when this build ships the one-click TestCo sample-data seed. */
	private static function has_sample_bundle(): bool {
		$p = self::sample_bundle_path();
		return $p && is_readable( $p );
	}

	/**
	 * Import a Zorderz bundle from a .zip already on disk (a server-side path, not an
	 * upload). Shared by the one-click sample-data loader. Returns [ notice, result|null ].
	 */
	private static function import_from_zip_path( string $path, bool $dry ): array {
		if ( ! $path || ! is_readable( $path ) ) {
			return array( array( 'type' => 'error', 'msg' => __( 'This copy of Zorderz has no sample company in it.', 'zorderz' ) ), null );
		}
		$users   = array();
		$prepare = static function ( array $bundle ) use ( $dry, &$users ) {
			$bundle   = self::prepare_sample_bundle( $bundle );
			$conflict = self::sample_user_conflicts( $bundle );
			if ( $conflict ) {
				/* translators: %s: accounts, like "#2 alex, #3 sam" */
				return ( $dry ? __( 'Trial run: loading would be refused.', 'zorderz' ) : __( 'The sample company was not loaded.', 'zorderz' ) ) . ' ' . sprintf( __( 'It would overwrite accounts that are on this site already (%s). Load the sample on a fresh install, or remove those accounts first.', 'zorderz' ), implode( ', ', $conflict ) );
			}
			if ( ! $dry ) {
				// The importer keeps an existing row's hash when the bundle's is empty. For sample
				// accounts that is wrong (a site that had 1.x up to 1.10.1 may hold a sample loaded with the file's own),
				// so every demo account gets a fresh random password on every load.
				foreach ( array_keys( (array) ( $bundle['users'] ?? array() ) ) as $i ) {
					$bundle['users'][ $i ]['user_pass'] = wp_hash_password( wp_generate_password( 32, true, true ) );
				}
			}
			$users = (array) ( $bundle['users'] ?? array() );
			return $bundle;
		};
		list( $notice, $result ) = self::import_file( $path, true, $dry, $prepare );
		if ( null === $result ) {
			return array( $notice, null );
		}
		if ( ! $dry ) {
			foreach ( $users as $u ) {
				if ( ! empty( $u['ID'] ) && get_userdata( (int) $u['ID'] ) ) {
					self::settle_sample_person( (int) $u['ID'] );
				}
			}
		}
		$result['sample'] = true;
		$notice['msg']    = $dry ? __( 'This was a trial run. Nothing was written.', 'zorderz' ) : __( 'The sample company TestCo is loaded.', 'zorderz' );
		return array( $notice, $result );
	}

	/** A made-up person who came in: marked as the sample's, and with the apps somebody new in that role would have on this site. */
	private static function settle_sample_person( int $id ): void {
		update_user_meta( $id, self::SAMPLE_USER_META, 1 );
		if ( class_exists( 'ZDZ_User_Roles' ) ) {
			ZDZ_User_Roles::set_default_apps( $id );
		}
	}

	/** User meta that marks an account as created by the sample loader. */
	const SAMPLE_USER_META = 'zdz_sample_user';

	/**
	 * Make a sample seed safe to load on any site, whatever the seed file carries:
	 *  - every demo account gets a fresh random password on this install (an empty hash makes
	 *    the importer mint one), so no two sites share a login and no published hash works;
	 *  - per-install state (debug switches, schema markers, the Web Push keypair) is dropped.
	 */
	public static function prepare_sample_bundle( array $bundle ): array {
		if ( ! empty( $bundle['users'] ) && is_array( $bundle['users'] ) ) {
			foreach ( $bundle['users'] as $i => $u ) {
				if ( is_array( $u ) ) {
					$bundle['users'][ $i ]['user_pass']           = '';
					$bundle['users'][ $i ]['user_activation_key'] = '';
				}
			}
		}
		if ( ! empty( $bundle['options'] ) && is_array( $bundle['options'] ) ) {
			foreach ( array_keys( $bundle['options'] ) as $name ) {
				if ( ! self::option_rule( (string) $name )['go'] ) {
					unset( $bundle['options'][ $name ] );
				}
			}
		}
		return $bundle;
	}

	/**
	 * Accounts on this site that loading the sample would overwrite: a sample user id that is
	 * already taken by an account the sample loader did not create, or the loader's own account.
	 *
	 * @return string[] Human-readable "#id login" labels; empty when the load is safe.
	 */
	private static function sample_user_conflicts( array $bundle ): array {
		$out    = array();
		$acting = get_current_user_id();
		foreach ( (array) ( $bundle['users'] ?? array() ) as $u ) {
			$id = (int) ( $u['ID'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$existing = get_userdata( $id );
			if ( ! $existing ) {
				continue;
			}
			if ( $id === $acting ) {
				$out[] = '#' . $id . ' ' . $existing->user_login;
				continue;
			}
			if ( get_user_meta( $id, self::SAMPLE_USER_META, true ) ) {
				continue; // created by this loader
			}
			// Loaded on a site that had 1.x, before the marker: the same login AND email as the
			// seed row means it is the sample's own demo account, not a real person's.
			$same_login = strtolower( (string) $existing->user_login ) === strtolower( (string) ( $u['user_login'] ?? '' ) );
			$same_email = strtolower( (string) $existing->user_email ) === strtolower( (string) ( $u['user_email'] ?? '' ) );
			if ( ! ( $same_login && $same_email ) ) {
				$out[] = '#' . $id . ' ' . $existing->user_login;
			}
		}
		return $out;
	}

	/**
	 * One-click loader for the bundled TestCo sample data. Unlike a full migration import,
	 * the shipped seed intentionally OMITS the owner account and the WordPress site settings,
	 * so loading it populates every app with a demo company WITHOUT replacing the account of
	 * the person loading it or reconfiguring their WordPress. Best on a fresh install.
	 */
	public static function handle_load_sample() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zdz_load_sample' );
		@set_time_limit( 0 );
		@ini_set( 'memory_limit', '512M' );

		$acting = get_current_user_id();
		$dry    = ! empty( $_POST['dry_run'] );

		list( $notice, $result ) = self::import_from_zip_path( self::sample_bundle_path(), $dry );
		if ( ! $dry && 'success' === ( $notice['type'] ?? '' ) && class_exists( 'ZDZ_Tour' ) ) {
			// The sample is in: the guided tour is offered from now on, and the notice points to it.
			ZDZ_Tour::mark_sample_loaded( $acting );
			$notice['link'] = array(
				'url'  => add_query_arg( 'zdz_tour', 'start', home_url( '/' ) ),
				'text' => __( 'Next: take the guided tour on your Home Screen', 'zorderz' ),
			);
		}
		self::back( $notice, is_array( $result ) ? $result : null );
	}

	/** One line an area, with what a file holds or an import brought: Area | Records | Settings | Files. */
	private static function area_table( array $areas, array $first ): void {
		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Part', 'zorderz' ) . '</th><th style="text-align:right">' . esc_html__( 'Records', 'zorderz' ) . '</th><th style="text-align:right">' . esc_html__( 'Settings', 'zorderz' ) . '</th><th style="text-align:right">' . esc_html__( 'Files', 'zorderz' ) . '</th></tr></thead><tbody>';
		$cell = static function ( $n ) { return '<td style="text-align:right">' . ( null === $n ? '' : esc_html( number_format_i18n( (int) $n ) ) ) . '</td>'; };
		$sum  = array( 0, 0, 0 );
		$rows = array();
		foreach ( $first as $r ) {
			$rows[] = $r;
		}
		foreach ( $areas as $area => $n ) {
			$rows[] = array( ZDZ_Company_Data::label( (string) $area ), $n['rows'], $n['settings'], $n['files'] );
		}
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r[0] ) . '</td>' . $cell( $r[1] ) . $cell( $r[2] ) . $cell( $r[3] ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $cell() escapes its number
			foreach ( array( 1, 2, 3 ) as $k ) {
				$sum[ $k - 1 ] += (int) $r[ $k ];
			}
		}
		echo '<tr><td><strong>' . esc_html__( 'Together', 'zorderz' ) . '</strong></td>' . $cell( $sum[0] ) . $cell( $sum[1] ) . $cell( $sum[2] ) . '</tr></tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $cell() escapes its number
	}

	/** What stays and why: a sentence a kind, then every single thing, app by app, for whoever wants to know. */
	private static function left_list( array $left ): void {
		$kinds = ZDZ_Company_Data::kinds();
		$who   = array();
		foreach ( $left as $area => $by ) {
			foreach ( (array) $by as $kind => $things ) {
				$who[ $kind ][ ZDZ_Company_Data::label( (string) $area ) ] = true;
			}
		}
		echo '<ul style="max-width:720px;list-style:disc;margin-left:1.4em">';
		foreach ( $kinds as $kind => $words ) {
			echo '<li><strong>' . esc_html( $words[0] ) . '.</strong> ' . esc_html( $words[1] );
			if ( ! empty( $who[ $kind ] ) ) {
				echo ' <span class="description">(' . esc_html( implode( ', ', array_keys( $who[ $kind ] ) ) ) . ')</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/** The whole list of what stays, as each app says it. */
	private static function stay_details(): void {
		$kinds = ZDZ_Company_Data::kinds();
		echo '<details style="max-width:920px"><summary>' . esc_html__( 'Everything that stays, app by app', 'zorderz' ) . '</summary>';
		foreach ( ZDZ_Company_Data::areas() as $list ) {
			$rows = array();
			foreach ( array( 'tables', 'columns', 'posts', 'settings', 'people', 'records' ) as $part ) {
				foreach ( $list[ $part ] as $name => $x ) {
					$rows[] = array( (string) $name, (string) ( $kinds[ $x[0] ][0] ?? '' ), (string) ( $x[1] ?? '' ) );
				}
			}
			foreach ( $list['rows'] as $name => $x ) {
				$rows[] = array( (string) $name, (string) ( $kinds[ $x[2] ][0] ?? '' ), (string) ( $x[3] ?? '' ) );
			}
			if ( ! $rows ) {
				continue;
			}
			echo '<h3>' . esc_html( $list['label'] ) . '</h3><table class="widefat striped"><tbody>';
			foreach ( $rows as $r ) {
				echo '<tr><td style="width:30%"><code>' . esc_html( $r[0] ) . '</code></td><td style="width:25%">' . esc_html( $r[1] ) . '</td><td>' . esc_html( $r[2] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</details>';
	}

	/** Is this a file to start with, made by a tool and not by a site: it says who made it, and names no site and no people? */
	private static function is_setup_file( array $bundle, array $head ): bool {
		return '' !== trim( is_scalar( $head['made_with'] ?? '' ) ? (string) ( $head['made_with'] ?? '' ) : '' ) && empty( $head['source_url'] ) && empty( $bundle['users'] );
	}

	/** What was left out because its number was taken, in one sentence. */
	private static function say_taken( array $taken, bool $dry ): string {
		$by = array();
		foreach ( $taken as $type => $n ) {
			$o    = get_post_type_object( (string) $type );
			$by[] = ( $o ? (string) $o->labels->name : (string) $type ) . ' (' . number_format_i18n( (int) $n ) . ')';
		}
		return sprintf(
			$dry
				/* translators: %s: kinds of records with their number, like "Media (2), Receipts (1)" */
				? __( 'Would be left out, because a page or a post of this site already has their number: %s. Read the file in on a fresh site, before anything else is written there.', 'zorderz' )
				/* translators: %s: kinds of records with their number, like "Media (2), Receipts (1)" */
				: __( 'Left out, because a page or a post of this site already has their number: %s. Read the file in on a fresh site, before anything else is written there.', 'zorderz' ),
			implode( ', ', $by )
		);
	}

	/**
	 * May a record of this kind have its own number here? What refers to it names that number, so it cannot get another.
	 * An empty draft makes way: WordPress writes one each time somebody opens "Add Post", and throws it away by itself.
	 */
	private static function has_room( int $id, string $type, bool $dry, array &$res ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_type, post_status FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
		if ( ! $row || $type === $row['post_type'] ) {
			return true;
		}
		if ( 'auto-draft' === $row['post_status'] ) {
			if ( ! $dry ) {
				wp_delete_post( $id, true );
			}
			return true;
		}
		$res['skipped'][]      = "{$type} {$id} (its number belongs to a {$row['post_type']})";
		$res['taken'][ $type ] = 1 + ( $res['taken'][ $type ] ?? 0 );
		return false;
	}

	/** Everything an import or a trial run counted, in one sentence, always with the same words: what a setup file's guide compares. */
	public static function in_one_sentence( array $r ): string {
		$sum = static function ( string $k ) use ( $r ): int { return is_array( $r[ $k ] ?? null ) ? (int) array_sum( $r[ $k ] ) : 0; };
		return ( empty( $r['dry_run'] ) ? 'Restored: ' : 'Would restore: ' ) . (int) ( $r['options'] ?? 0 ) . ' options, ' . (int) ( $r['wp_settings'] ?? 0 ) . ' site settings, ' . $sum( 'tables' ) . ' table rows, '
			. (int) ( $r['users'] ?? 0 ) . ' users, ' . (int) ( $r['attachments'] ?? 0 ) . ' attachments, ' . (int) ( $r['media_files'] ?? 0 ) . ' media files, ' . $sum( 'post_types' ) . ' post-type records, ' . $sum( 'taxonomies' ) . ' taxonomy terms.';
	}

	/** What an import, or a trial run, did. */
	private static function render_result( array $r ): void {
		$dry   = ! empty( $r['dry_run'] );
		$names = static function ( array $counts ) {
			$out = array();
			foreach ( $counts as $name => $n ) {
				$out[] = $name . ' (' . number_format_i18n( (int) $n ) . ')';
			}
			return implode( ', ', $out );
		};
		echo '<h2 class="title">' . esc_html( $dry ? __( 'What the file would bring', 'zorderz' ) : __( 'What came in', 'zorderz' ) ) . '</h2>';
		self::area_table( self::by_area( $r ), array(
			array( __( 'People and their sign-ins', 'zorderz' ), (int) ( $r['users'] ?? 0 ), null, null ),
			array( __( 'Media library', 'zorderz' ), (int) ( $r['attachments'] ?? 0 ), null, (int) ( $r['media_files'] ?? 0 ) ),
			array( __( 'WordPress: title, time zone and the like', 'zorderz' ), null, (int) ( $r['wp_settings'] ?? 0 ), null ),
		) );
		echo '<p class="description" style="max-width:720px" id="zdz-dp-sentence">' . esc_html( self::in_one_sentence( $r ) ) . '</p>';
		$say = array();
		if ( ! empty( $r['missing'] ) ) {
			/* translators: %s: tables with their number of rows, like "zrp_signs (12)" */
			$say[] = sprintf( __( 'Not brought in, because this site has no place for them: %s. Is the app switched on here, and is Zorderz as new as on the other site?', 'zorderz' ), $names( $r['missing'] ) );
		}
		if ( ! empty( $r['lost'] ) ) {
			/* translators: %s: tables with their number of rows */
			$say[] = sprintf( __( 'Records that could not be brought in, because the file does not hold what they are found by or this site refused them: %s.', 'zorderz' ), $names( $r['lost'] ) );
		}
		if ( ! empty( $r['taken'] ) ) {
			$say[] = self::say_taken( $r['taken'], $dry );
		}
		if ( ! empty( $r['short'] ) ) {
			/* translators: %s: tables with their number of rows */
			$say[] = sprintf( __( 'The file is not whole. Records that should be in it and are not: %s. Make a new file on the other site.', 'zorderz' ), $names( $r['short'] ) );
		}
		if ( ! empty( $r['files_left'] ) ) {
			$by = array();
			foreach ( $r['files_left'] as $area => $n ) {
				$by[ ZDZ_Company_Data::label( (string) $area ) ] = $n;
			}
			/* translators: %s: apps with their number of files */
			$say[] = sprintf( __( 'Files that found no place here: %s. Is the app switched on, and can this server write into its folder?', 'zorderz' ), $names( $by ) );
		}
		if ( ! empty( $r['refused'] ) ) {
			/* translators: %s: a number */
			$say[] = sprintf( _n( '%s value was locked with another site\'s key and is empty here.', '%s values were locked with another site\'s key and are empty here.', (int) $r['refused'], 'zorderz' ), number_format_i18n( (int) $r['refused'] ) );
		}
		if ( ! empty( $r['kept'] ) ) {
			/* translators: %s: names of settings */
			$say[] = sprintf( __( 'This site has its own, and keeps it: %s.', 'zorderz' ), implode( ', ', $r['kept'] ) );
		}
		if ( ! empty( $r['errors'] ) ) {
			/* translators: %s: the database's own words, first ones only */
			$say[] = sprintf( __( 'What the database said: %s', 'zorderz' ), implode( ' | ', array_slice( array_map( 'strval', array_values( $r['errors'] ) ), 0, 5 ) ) );
		}
		if ( ! empty( $r['older'] ) && empty( $r['sample'] ) && empty( $r['setup'] ) ) {
			$say[] = __( 'The file was made by an earlier version of Zorderz, which left things out: the jobs themselves, the records of the newer apps, the documents in Knowledge and the links customers hold to their receipts. If the other site still runs, bring it up to date and make a new file.', 'zorderz' );
		}
		if ( $say ) {
			echo '<ul style="max-width:720px;list-style:disc;margin-left:1.4em">';
			foreach ( $say as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
		}
		if ( ! empty( $r['setup'] ) && ! $dry ) {
			echo '<h3>' . esc_html__( 'What to do next', 'zorderz' ) . '</h3><ol style="max-width:720px">';
			echo '<li>' . wp_kses( sprintf( /* translators: %s: a link's address */ __( 'Look over your name, colors, and ways to pay under <a href="%s">Zorderz → Business Profile</a>, and add your logo there.', 'zorderz' ), esc_url( admin_url( 'admin.php?page=zdz-business-profile' ) ) ), array( 'a' => array( 'href' => array() ) ) ) . '</li>';
			echo '<li>' . wp_kses( sprintf( /* translators: %s: a link's address */ __( 'Your prices are under <a href="%s">Zorderz → Item Engine</a>.', 'zorderz' ), esc_url( admin_url( 'admin.php?page=zdz-item-engine' ) ) ), array( 'a' => array( 'href' => array() ) ) ) . '</li>';
			echo '<li>' . esc_html__( 'Do not read the file in again once you work with Zorderz: it would put these prices and details back.', 'zorderz' ) . '</li></ol>';
		}
		if ( ! $dry && empty( $r['sample'] ) && empty( $r['setup'] ) ) {
			echo '<h3>' . esc_html__( 'What to do next', 'zorderz' ) . '</h3><ol style="max-width:720px">';
			echo '<li>' . wp_kses( sprintf( /* translators: %s: a link's address */ __( 'Type your keys again on <a href="%s">Zorderz → Credentials</a>, and connect the calendar, the mailboxes and the hub.', 'zorderz' ), esc_url( admin_url( 'admin.php?page=zdz-core-credentials' ) ) ), array( 'a' => array( 'href' => array() ) ) ) . '</li>';
			echo '<li>' . esc_html__( 'Have your agreements key and the recovery code for Private documents at hand. The new site asks for each once.', 'zorderz' ) . '</li>';
			echo '<li>' . esc_html__( 'What writes to your billing system by itself, and what an account in Privacy View may open, is off here. Turn on again what you want: the Document desk, writing into people\'s calendars, the apps in Privacy View.', 'zorderz' ) . '</li>';
			echo '<li>' . esc_html__( 'Tell people to add their passkey again, and to allow notices on their phone again. Their passwords work as before.', 'zorderz' ) . '</li>';
			echo '<li>' . esc_html__( 'Switch the old site off, or at least take its keys away. Two sites with the same keys would both write to your customers.', 'zorderz' ) . '</li></ol>';
		}
	}

	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$counts     = self::manifest_counts();
		$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=zdz_data_export' ), 'zdz_data_export' );
		$uid        = get_current_user_id();
		$notice     = get_transient( 'zdz_dp_notice_' . $uid );
		$result     = get_transient( 'zdz_dp_result_' . $uid );
		$made       = get_transient( 'zdz_dp_made_' . $uid );
		delete_transient( 'zdz_dp_notice_' . $uid );
		delete_transient( 'zdz_dp_result_' . $uid );

		echo '<div class="wrap"><h1>' . esc_html__( 'Company Data', 'zorderz' ) . '</h1>';
		echo '<p style="max-width:720px">' . esc_html__( 'Take everything your business keeps in Zorderz to another site, or keep it as a copy. You get one file: the records of every app, their settings, the people with their roles and passwords, the photos and the documents. Read it in on a fresh site and carry on there.', 'zorderz' ) . '</p>';
		echo '<p style="max-width:720px"><strong>' . esc_html__( 'Keep this file under lock and key.', 'zorderz' ) . '</strong> ' . esc_html__( 'It holds your customers, your prices and your people. Do not send it by email, and delete it when you are done.', 'zorderz' ) . '</p>';

		if ( $notice ) {
			$link = '';
			if ( ! empty( $notice['link']['url'] ) && ! empty( $notice['link']['text'] ) ) {
				$link = ' <a class="button button-primary" href="' . esc_url( $notice['link']['url'] ) . '">' . esc_html( $notice['link']['text'] ) . '</a>';
			}
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link is built from esc_url() and esc_html() above.
		}
		if ( is_array( $result ) ) {
			self::render_result( $result );
		}

		// Sample-data card (only when this build ships the bundled TestCo seed).
		if ( self::has_sample_bundle() ) {
			echo '<h2 class="title">' . esc_html__( 'Sample company', 'zorderz' ) . '</h2>';
			echo '<p style="max-width:720px">' . esc_html__( 'New to Zorderz? Load TestCo, a complete made-up business with a product catalog, a price list, estimates, invoices, a team, chats and documents, and look at every app with something in it before you enter your own. Once it is in, the Home Screen offers a guided tour of the app and one test job.', 'zorderz' ) . '</p>';
			echo '<p style="max-width:720px">' . esc_html__( 'It adds made-up records and accounts. Each account has its own random password, so nobody can sign in as one of them until you set a new one. Your own account and the title of your site stay as they are; what you typed in the Business Profile becomes the sample\'s. Use it on a fresh install: if an account on this site already has the number of one of the made-up ones, nothing is loaded. Loading it again only refreshes it.', 'zorderz' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'zdz_load_sample' );
			echo '<input type="hidden" name="action" value="zdz_load_sample">';
			echo '<p><label><input type="checkbox" name="dry_run" value="1" checked> ' . esc_html__( 'Only show me what it would bring (nothing is written)', 'zorderz' ) . '</label></p>';
			echo '<p><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Load the sample company', 'zorderz' ) . '</button></p>';
			echo '</form><hr>';
		}

		// Export card.
		echo '<h2 class="title">' . esc_html__( 'Make the file', 'zorderz' ) . '</h2>';
		if ( is_array( $made ) && isset( $made['areas'] ) ) {
			echo '<div class="notice notice-success inline" id="zdz-dp-made"><p><strong>';
			/* translators: 1: a day and time, 2: a size, like "12 MB" */
			echo esc_html( sprintf( __( 'The file you made on %1$s (%2$s) holds:', 'zorderz' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $made['at'] ), size_format( (int) $made['bytes'], 1 ) ) );
			echo '</strong></p>';
			$order = array_flip( array_keys( ZDZ_Company_Data::areas() ) );
			uksort( $made['areas'], static function ( $a, $b ) use ( $order ) { return ( $order[ $a ] ?? 999 ) <=> ( $order[ $b ] ?? 999 ); } );
			self::area_table( $made['areas'], array(
				array( __( 'People and their sign-ins', 'zorderz' ), (int) $made['people'], null, null ),
				array( __( 'Media library', 'zorderz' ), (int) $made['media'], null, (int) $made['media_files'] ),
				array( __( 'WordPress: title, time zone and the like', 'zorderz' ), null, (int) $made['wp_settings'], null ),
			) );
			$own = 0;
			foreach ( (array) $made['left'] as $by ) {
				foreach ( (array) ( $by['own'] ?? array() ) as $n ) {
					$own += (int) $n;
				}
			}
			if ( $own ) {
				/* translators: %s: a number */
				echo '<p>' . esc_html( sprintf( _n( '%s record that a person keeps for themselves was left out.', '%s records that people keep for themselves were left out.', $own, 'zorderz' ), number_format_i18n( $own ) ) ) . '</p>';
			}
			if ( ! empty( $made['keys'] ) ) {
				/* translators: %s: a number */
				echo '<p>' . esc_html( sprintf( _n( 'One of your keys stood in somebody\'s words in %s place. It was taken out of the file. Change that key, and delete the words.', 'Your keys stood in somebody\'s words in %s places. They were taken out of the file. Change those keys, and delete the words.', (int) $made['keys'], 'zorderz' ), number_format_i18n( (int) $made['keys'] ) ) ) . '</p>';
			}
			echo '<p></p></div>';
		}
		$shown = is_array( $made ) && isset( $made['areas'] );
		echo $shown ? '<details><summary>' . esc_html__( 'What a new file would hold right now', 'zorderz' ) . '</summary>' : '<p>' . esc_html__( 'This is what the file would hold right now:', 'zorderz' ) . '</p>';
		self::area_table( self::by_area( $counts ), array(
			array( __( 'People and their sign-ins', 'zorderz' ), $counts['users'], null, null ),
			array( __( 'Media library', 'zorderz' ), $counts['attachments'], null, $counts['media_files'] ),
			array( __( 'WordPress: title, time zone and the like', 'zorderz' ), null, $counts['wp_settings'], null ),
		) );
		echo '<p class="description" style="max-width:720px">' . esc_html__( 'What a person keeps for themselves alone, such as a private note, stays here and is not counted. To move that too, copy the site\'s database.', 'zorderz' ) . '</p>';
		if ( $shown ) {
			echo '</details>';
		}
		$unknown = self::unknown_tables();
		if ( $unknown ) {
			/* translators: %s: names of tables */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'These records are on this site and no app here knows them, so they are not in the file: %s. Is an app switched off?', 'zorderz' ), implode( ', ', $unknown ) ) ) . '</p></div>';
		}
		echo '<p style="margin-top:12px"><a class="button button-primary button-hero" id="zdz-dp-make" href="' . esc_url( $export_url ) . '">' . esc_html__( 'Make the file and download it', 'zorderz' ) . '</a></p>';
		echo '<p class="description" id="zdz-dp-wait" style="max-width:720px">' . esc_html__( 'A big business takes a few minutes. When the file is here, this page says what is in it.', 'zorderz' ) . '</p>';
		// The download leaves this page standing: it looks for the note the download brings, and shows itself again.
		wp_print_inline_script_tag( "(function(){var a=document.getElementById('zdz-dp-make');if(!a){return;}a.addEventListener('click',function(){var was=read(),n=0,t=setInterval(function(){var now=read();if(now&&now!==was){clearInterval(t);location.reload();}else if(++n>1800){clearInterval(t);}},1000);});function read(){var m=document.cookie.match(/(?:^|; )zdz_dp_made=(\\d+)/);return m?m[1]:'';}})();" );

		echo '<h3>' . esc_html__( 'What stays on this site, and why', 'zorderz' ) . '</h3>';
		self::left_list( $counts['left'] );
		foreach ( ZDZ_Company_Data::areas() as $list ) {
			foreach ( $list['says'] as $line ) {
				echo '<p style="max-width:720px">' . esc_html( (string) $line ) . '</p>';
			}
		}
		self::stay_details();

		// Import card.
		echo '<hr><h2 class="title">' . esc_html__( 'Read a file in', 'zorderz' ) . '</h2>';
		echo '<p style="max-width:720px"><strong>' . esc_html__( 'Only on a fresh site.', 'zorderz' ) . '</strong> ' . esc_html__( 'Every record keeps its number, so that an invoice still finds its job. A record that is here already under the same number is replaced. That is true of accounts too: if the owner of the other site has the number of your account, it becomes theirs, and you stay signed in. Do the trial run first. It writes nothing and shows what would come in.', 'zorderz' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data">';
		wp_nonce_field( 'zdz_data_import' );
		echo '<input type="hidden" name="action" value="zdz_data_import">';
		echo '<p><input type="file" name="zdz_bundle" accept=".zip,.json,application/zip,application/json" required></p>';
		/* translators: %s: a size, like "64 MB" */
		echo '<p class="description">' . esc_html( sprintf( __( 'This server takes files up to %s. If yours is bigger, ask your host to raise the upload limit of PHP for a day.', 'zorderz' ), size_format( wp_max_upload_size() ) ) ) . '</p>';
		echo '<p><label><input type="checkbox" name="dry_run" value="1" checked> ' . esc_html__( 'Trial run (nothing is written)', 'zorderz' ) . '</label></p>';
		echo '<p><button type="submit" class="button button-secondary">' . esc_html__( 'Read the file in', 'zorderz' ) . '</button></p>';
		echo '</form>';
		echo '</div>';
	}
}
