<?php
/**
 * ZJOB_Project_People — the people on a project, by the step they take.
 *
 * FIVE STEPS. seller (who sold it), installer (who does the work), installer2 (the second
 * installer of a job split between two people), orderer (who orders its materials), preparer
 * (who prepares it in the shop). Team Roles names a task after one of these (`job_role`), so a
 * person's own Sell / Install marks can stand for the step.
 *
 * WHO MAY TAKE A STEP. Only someone the tier ladder lets work in the app (ZDZ_Capabilities: viewer
 * and up; a seller staff and up), never the shared device.
 *
 * WHICH STEPS A PROJECT HAS. Everyone has a seller and an installer. The second installer is there when
 * Territories gave the work to two people. The orderer: when the job's kinds are ones the business orders
 * materials for, or an order is on it. The preparer: when the kinds are ones the shop prepares; where the
 * business has named no such kinds, whenever the preparation app is here. A step somebody is confirmed for
 * is always there.
 *
 * WHO IS SUGGESTED (candidates()), worked out on every read from what the site already holds, each with why:
 *   seller      who holds the salesperson code on the estimate or on a job; who wrote the estimate; who made a
 *               job of it
 *   installer   who is on its visit; who holds one of its jobs; the members of a team it belongs to
 *               (ZJOB_Part_Teams); the people who work in the field. Territories' suggestion stands first
 *               (ZJOB_Installer_Suggest)
 *   orderer     who placed an order for it; the people who order materials, team members first
 *   preparer    the people who prepare in the shop
 * Where Team Roles has marks for the task named after a step, who Can comes first, then who is Learning, then
 * the rest; nobody is hidden for want of a mark.
 *
 * NOTHING IS SET UNTIL SOMEONE CONFIRMS. A confirmation is a row in {prefix}zjob_project_people (who,
 * which step, who confirmed, when); a new one ends the old one (ended_at/by kept), and clearing ends it
 * without a new one.
 *
 * WHO MAY CONFIRM: the admin tier, or someone on the project (its originator, a job's creator or assignee, who
 * holds its salesperson code). Reading it through a grant is not enough. One more, for their own step only: the
 * people who order materials may say who orders, and the people who prepare in the shop who prepares, on any
 * Project they may open.
 *
 * WHO MAY BE CONFIRMED: one of the step's suggestions or, for the admin tier, anyone who can take the step; and
 * only someone who can get to it: who can open the Project today, or whose step it is on every job (the people the
 * business has order its materials, or prepare in its shop). Being confirmed opens this one Project to them, for
 * reading, never its amounts (Zjob_Project_Visibility).
 *
 * MESSAGES. A colleague in the People block is reached in Messages (ajax_message()): the button makes the
 * conversation and opens it, and sends nothing.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-visits.php';
require_once __DIR__ . '/class-zjob-installer-suggest.php';

if ( ! class_exists( 'ZJOB_Project_People' ) ) {

	class ZJOB_Project_People {

		const ROLES = array( 'seller', 'installer', 'installer2', 'orderer', 'preparer' );

		const OPT_READY = 'zjob_people_ready';

		/** How many suggestions a step shows. */
		const MAX_CANDS = 8;

		/** @var bool|null */
		private static $ready = null;

		/** @var array<string,?array> "asker|step" => Team Roles' levels, once a request */
		private static $levels = array();

		/** @var array<int,string[]>|null person => salesperson codes, once a request */
		private static $codes = null;

		/** Forget what this request has read (tests; a change in the same request). */
		public static function flush_memo(): void {
			self::$ready  = null;
			self::$levels = array();
			self::$codes  = null;
		}

		public static function init(): void {
			add_action( 'wp_ajax_zjob_project_person', array( __CLASS__, 'ajax_set' ) );
			add_action( 'wp_ajax_zjob_people_message', array( __CLASS__, 'ajax_message' ) );
			// No _nopriv variant.
		}

		public static function table(): string {
			global $wpdb;
			return $wpdb->prefix . 'zjob_project_people';
		}

		public static function install(): void {
			global $wpdb;
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$t = self::table();
			dbDelta( "CREATE TABLE {$t} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				project_id VARCHAR(64) NOT NULL DEFAULT '',
				role VARCHAR(16) NOT NULL DEFAULT '',
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				decision_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				confirmed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				confirmed_at DATETIME NULL DEFAULT NULL,
				ended_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				ended_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY project_role (project_id, role),
				KEY user_id (user_id)
			) " . $wpdb->get_charset_collate() . ';' );
			$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
			update_option( self::OPT_READY, $ok ? 1 : 0, true );
			self::$ready = null;
		}

		public static function ready(): bool {
			if ( null === self::$ready ) {
				self::$ready = 1 === (int) get_option( self::OPT_READY, 0 );
			}
			return self::$ready;
		}

		/** The words people read for each step. */
		public static function labels(): array {
			return array(
				'seller'     => __( 'Salesperson', 'zorderz' ),
				'installer'  => ZJOB_Visits::person_word(),
				'installer2' => ZJOB_Visits::person_word( true ),
				'orderer'    => __( 'Orders materials', 'zorderz' ),
				'preparer'   => __( 'Prepares in the shop', 'zorderz' ),
			);
		}

		/** May this person take this step? Viewer and up (a seller staff and up); never the shared device. */
		public static function eligible( int $uid, string $role ): bool {
			if ( $uid <= 0 || ! in_array( $role, self::ROLES, true ) ) {
				return false;
			}
			if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) ) {
				return false;
			}
			if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
				return false;
			}
			if ( ! class_exists( 'ZDZ_Capabilities' ) || ! method_exists( 'ZDZ_Capabilities', 'tier_of' ) ) {
				return false; // no ladder to ask: nobody is placed
			}
			$tier = (string) ZDZ_Capabilities::tier_of( $uid );
			if ( 'seller' === $role ) {
				return in_array( $tier, array( 'staff', 'admin' ), true );
			}
			return in_array( $tier, array( 'viewer', 'staff', 'admin' ), true );
		}

		/** Who is confirmed on a project: role => { user_id, by, at, decision_id }. */
		public static function confirmed( string $project_id ): array {
			global $wpdb;
			if ( '' === $project_id || ! self::ready() ) {
				return array();
			}
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT role, user_id, decision_id, confirmed_by, confirmed_at FROM ' . self::table() . ' WHERE ended_at IS NULL AND project_id = %s ORDER BY id ASC', $project_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the id is a placeholder.
			$out  = array();
			foreach ( $rows as $r ) {
				$out[ (string) $r['role'] ] = array( 'user_id' => (int) $r['user_id'], 'by' => (int) $r['confirmed_by'], 'at' => (string) $r['confirmed_at'], 'decision_id' => (int) $r['decision_id'] );
			}
			return $out;
		}

		/** Is this person of the admin tier? */
		public static function is_admin( int $uid ): bool {
			return $uid > 0 && class_exists( 'ZDZ_Capabilities' ) && method_exists( 'ZDZ_Capabilities', 'tier_of' ) && 'admin' === (string) ZDZ_Capabilities::tier_of( $uid );
		}

		/** The shared device is not a person. */
		private static function is_device( int $uid ): bool {
			return ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) )
				|| ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) );
		}

		/**
		 * May $uid confirm people on this project? The admin tier, or someone on the project; with $role named, also the
		 * people whose step it is on every job, when they may open the Project. Never the shared device.
		 *
		 * @param string     $role    one of ROLES, or '' for any
		 * @param array|null $project the Project as Zjob_Project::get() gives it, when it is at hand
		 */
		public static function may_confirm( int $uid, string $project_id, string $role = '', ?array $project = null ): bool {
			if ( $uid <= 0 || '' === $project_id || self::is_device( $uid ) ) {
				return false;
			}
			if ( class_exists( 'ZJOB_Project_PV_Test' ) && ! ZJOB_Project_PV_Test::sees( $uid, $project_id ) ) {
				return false; // a Privacy View account's test, asked before the tier
			}
			if ( self::is_admin( $uid ) ) {
				return true;
			}
			if ( ! class_exists( 'Zjob_Project' ) || ! method_exists( 'Zjob_Project', 'participant_ids' ) ) {
				return false;
			}
			if ( in_array( $uid, Zjob_Project::participant_ids( $project_id ), true ) ) {
				return true;
			}
			if ( ! class_exists( 'Zjob_Project_Visibility' ) ) {
				return false;
			}
			$project = $project ?? Zjob_Project::get( $project_id );
			if ( ! $project ) {
				return false;
			}
			if ( in_array( Zjob_Project_Visibility::relationship( $uid, $project, false ), array( Zjob_Project_Visibility::REL_ALL, Zjob_Project_Visibility::REL_RELATED ), true ) ) {
				return true;
			}
			return self::is_owner( $uid, $role ) && Zjob_Project_Visibility::may_view_project( $uid, $project );
		}

		/** May this person open the Project by something else than being confirmed on it? */
		private static function opens( int $uid, array $project ): bool {
			return class_exists( 'Zjob_Project_Visibility' ) && Zjob_Project_Visibility::may_view_project( $uid, array( 'confirmed' => array() ) + $project );
		}

		/** Does the business have this person do this step on every job? */
		private static function is_owner( int $uid, string $role ): bool {
			$step = array( 'orderer' => 'order', 'preparer' => 'cut' )[ $role ] ?? '';
			return '' !== $step && class_exists( 'ZJOB_My_Next' ) && in_array( $uid, ZJOB_My_Next::owners()[ $step ], true );
		}

		/** Would this person get to the step here, if they were confirmed on it? */
		private static function gets_to( int $uid, string $role, array $project ): bool {
			return self::is_owner( $uid, $role ) || self::opens( $uid, $project );
		}

		/**
		 * Can a confirmed person still take the step here? Not once they left, became the shared device, cannot get to the
		 * Project or (to prepare) to the preparation app. Asked beside their own confirmation, or it would keep itself alive.
		 */
		public static function still_able( int $uid, string $role, array $project ): bool {
			if ( ! self::eligible( $uid, $role ) || ! get_userdata( $uid ) ) {
				return false;
			}
			if ( 'preparer' === $role && class_exists( 'ZPREP_Dashboard' ) && method_exists( 'ZPREP_Dashboard', 'user_can_access' ) && ! ZPREP_Dashboard::user_can_access( $uid ) ) {
				return false;
			}
			return self::gets_to( $uid, $role, $project );
		}

		/**
		 * Confirm (or, with $user_id 0, clear) the person for one step.
		 *
		 * @param int $decision_id a Territories decision the caller holds; without one, the decision that stands for this
		 *                         job is looked up. It is reported back once a part (ZJOB_Installer_Suggest)
		 * @return array|WP_Error the project's confirmed people
		 */
		public static function set( string $project_id, string $role, int $user_id, int $actor, int $decision_id = 0 ) {
			global $wpdb;
			if ( ! self::ready() ) {
				return new WP_Error( 'zjob_people', __( 'The people on a job cannot be saved yet. Reload in a moment.', 'zorderz' ) );
			}
			if ( ! in_array( $role, self::ROLES, true ) ) {
				return new WP_Error( 'zjob_people', __( 'That is not a step on a job.', 'zorderz' ) );
			}
			$project = class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $project_id ) : null;
			if ( ! $project || ! Zjob_Project_Visibility::may_view_project( $actor, $project ) ) {
				return new WP_Error( 'zjob_people_missing', __( 'That project is not available.', 'zorderz' ) ); // one answer for a missing one and a forbidden one
			}
			if ( ! self::may_confirm( $actor, $project_id, $role, $project ) ) {
				return new WP_Error( 'zjob_people_denied', __( 'You can confirm people only on jobs you are part of.', 'zorderz' ) );
			}
			$jobs = Zjob_Project::jobs_for( $project_id );
			$cur  = self::confirmed( $project_id );
			// The decision whoever confirms reports. A change of somebody already confirmed never asks anew.
			$ter = null;
			if ( $user_id > 0 && in_array( $role, array( 'installer', 'installer2' ), true ) ) {
				$ter = isset( $cur[ $role ] ) ? ( ZJOB_Installer_Suggest::won( $project, $jobs ) ? ZJOB_Installer_Suggest::kept( $project_id ) : null ) : ZJOB_Installer_Suggest::ask( $project, $jobs, $actor, false );
			}
			if ( ! in_array( $role, self::roles_for( $project, $jobs ), true ) ) {
				return new WP_Error( 'zjob_people', __( 'That step is not on this project.', 'zorderz' ) );
			}
			// On a Privacy View account's test Project, only the two of it.
			$own = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::tested_own( $project_id ) : 0;
			if ( $user_id > 0 ) {
				if ( ! self::eligible( $user_id, $role ) || $own < 0 || ( $own > 0 && ! ZJOB_Project_PV_Test::sees_pv( $user_id, $own ) ) ) {
					return new WP_Error( 'zjob_people', __( 'That person cannot take this step.', 'zorderz' ) );
				}
				if ( ! self::is_admin( $actor ) && ! in_array( $user_id, array_column( self::candidates( $project, $jobs, array( 'territories' => $ter, 'roles' => false, 'uncut' => true ) )[ $role ] ?? array(), 'user_id' ), true ) ) {
					return new WP_Error( 'zjob_people', __( 'That person is not one of the suggestions for this step.', 'zorderz' ) );
				}
				if ( ! self::gets_to( $user_id, $role, $project ) ) {
					return new WP_Error( 'zjob_people', __( 'That person cannot open this project, so it could not be their step. Give them a job or a visit on it first.', 'zorderz' ) );
				}
			}
			if ( (int) ( $cur[ $role ]['user_id'] ?? 0 ) === $user_id ) {
				return $cur; // already so
			}
			$now = current_time( 'mysql', true );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET ended_at = %s, ended_by = %d WHERE ended_at IS NULL AND project_id = %s AND role = %s', $now, $actor, $project_id, $role ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; values are placeholders.
			if ( $user_id > 0 ) {
				$did = $decision_id > 0 ? $decision_id : (int) ( $ter['decision_id'] ?? 0 );
				if ( ! $wpdb->insert( self::table(), array( 'project_id' => $project_id, 'role' => $role, 'user_id' => $user_id, 'decision_id' => max( 0, $did ), 'confirmed_by' => $actor, 'confirmed_at' => $now ) ) ) {
					return new WP_Error( 'zjob_people', __( 'That could not be saved. Try again.', 'zorderz' ) );
				}
				// "A project step is yours" when someone else confirmed them (never for the seller step).
				if ( class_exists( 'ZJOB_Accept_Notice' ) ) {
					ZJOB_Accept_Notice::step_assigned( $project_id, $role, $user_id, $actor );
				}
				if ( 0 === $own ) {
					ZJOB_Installer_Suggest::confirmed( $project_id, $role, $user_id, $ter, self::job_number( $project_id ) );
				}
			}
			return self::confirmed( $project_id );
		}

		/** The project's display code when it is a short number Territories can keep, else ''. Never a title. */
		private static function job_number( string $project_id ): string {
			$p    = class_exists( 'Zjob_Project' ) ? Zjob_Project::get_raw( $project_id ) : null;
			$code = is_array( $p ) ? (string) ( $p['human_code'] ?? '' ) : '';
			return preg_match( '/^[A-Z#-]{0,4}\d{1,10}$/i', $code ) ? $code : '';
		}

		/**
		 * Ask Territories who should do this won job (territories.installer_for, a read, as the signed-in
		 * person). $lines are the job's lines ({name, desc} or an estimate's {description, sub_description});
		 * never the customer. Null when Territories is not here or gives no answer.
		 */
		public static function ask_installer( string $project_id, array $lines, string $zip = '', int $seller = 0, string $reference = '', string $city = '' ): ?array {
			if ( '' === $project_id || ! class_exists( 'ZDZ_Capabilities' ) || ! method_exists( 'ZDZ_Capabilities', 'get' ) ) {
				return null;
			}
			if ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $project_id ) ) {
				return null; // a test is never put to Territories: it would count among its won work
			}
			try {
				if ( ! ZDZ_Capabilities::get( 'territories.installer_for' ) ) {
					return null;
				}
				$a = ZDZ_Capabilities::invoke( 'territories.installer_for', array(
					'zip'            => $zip,
					'city'           => $city,
					'reference'      => $reference,
					'lines'          => array_slice( array_values( $lines ), 0, 60 ),
					'seller_user_id' => $seller,
					'key'            => 'project-' . $project_id,
					'pairs'          => true,
				) );
			} catch ( \Throwable $e ) {
				return null;
			}
			return ( is_array( $a ) && ! empty( $a['success'] ) && empty( $a['denied'] ) ) ? $a : null;
		}

		/* ── who sold it, and which steps there are ─────────────────────────────────────────────────────────── */

		/** person => their salesperson codes, for everybody who has one. Never the shared device. */
		private static function codes(): array {
			if ( null === self::$codes ) {
				self::$codes = array();
				$ids         = array_map( static function ( $u ) { return (int) ( is_object( $u ) ? $u->ID : $u ); }, class_exists( 'ZJOB_Scope' ) && function_exists( 'get_users' ) ? (array) get_users( array( 'fields' => 'ID', 'number' => 2000 ) ) : array() );
				if ( $ids && function_exists( 'update_meta_cache' ) ) {
					update_meta_cache( 'user', $ids ); // one statement for everybody's, not one each
				}
				foreach ( $ids as $uid ) {
					$mine = $uid > 0 && ! self::is_device( $uid ) ? ZJOB_Scope::sp_codes_for( $uid ) : array();
					if ( $mine ) {
						self::$codes[ $uid ] = $mine;
					}
				}
			}
			return self::$codes;
		}

		/** The people who hold a salesperson code. @return int[] */
		public static function code_holders( string $code ): array {
			$code = strtoupper( trim( $code ) );
			return '' === $code ? array() : array_keys( array_filter( self::codes(), static function ( $mine ) use ( $code ) {
				return in_array( $code, $mine, true );
			} ) );
		}

		/** The salesperson codes on a Project: on its estimates (as Estimates reads them) and on its jobs. @return string[] */
		public static function codes_on( array $project, array $jobs ): array {
			$out = array( strtoupper( (string) ( $project['sp_code'] ?? '' ) ) => true );
			foreach ( class_exists( 'ZJOB_Part_Sold' ) && class_exists( 'ZEST_Salesperson' ) ? ZJOB_Part_Sold::shown( (string) ( $project['id'] ?? '' ) ) : array() as $row ) {
				foreach ( (array) ( ZEST_Salesperson::for_row( $row )['salesperson_initials'] ?? array() ) as $c ) {
					$out[ strtoupper( (string) $c ) ] = true;
				}
			}
			foreach ( $jobs as $j ) {
				$out[ strtoupper( trim( (string) ( $j['sp_code'] ?? '' ) ) ) ] = true;
			}
			unset( $out[''] );
			return array_map( 'strval', array_keys( $out ) );
		}

		/** The one person whose sale it is: the confirmed seller, else whoever alone holds the codes on it, else 0. */
		public static function seller_of( array $project, array $jobs ): int {
			$c = self::confirmed( (string) ( $project['id'] ?? '' ) );
			if ( ! empty( $c['seller']['user_id'] ) ) {
				return (int) $c['seller']['user_id'];
			}
			$who = array();
			foreach ( self::codes_on( $project, $jobs ) as $code ) {
				$who = array_merge( $who, self::code_holders( $code ) );
			}
			$who = array_values( array_unique( $who ) );
			return 1 === count( $who ) ? $who[0] : 0;
		}

		/** Which steps this Project has, in the order they are shown. */
		public static function roles_for( array $project, array $jobs ): array {
			$pid   = (string) ( $project['id'] ?? '' );
			$on    = self::confirmed( $pid );
			$rules = ZJOB_My_Next::step_rules();
			$kinds = ZJOB_My_Next::kinds_of( $jobs );
			$has   = array(
				'seller'     => true,
				'installer'  => true,
				'installer2' => ZJOB_Installer_Suggest::two_parts( $pid ),
				'orderer'    => ZJOB_My_Next::kinds_need_order( $kinds, $rules['order'] ) || ( class_exists( 'ZJOB_Project_Orders' ) && ZJOB_Project_Orders::for_project( $pid ) ),
				'preparer'   => $rules['cut'] ? (bool) array_intersect( $kinds, $rules['cut'] ) : class_exists( 'ZPREP_Dashboard' ),
			);
			return array_values( array_filter( self::ROLES, static function ( $r ) use ( $has, $on ) {
				return $has[ $r ] || isset( $on[ $r ] );
			} ) );
		}

		/* ── the suggestions ────────────────────────────────────────────────────────────────────────────────── */

		/**
		 * Who Team Roles marks for the task named after this step: [ user id => 'can' | 'learning' ]. Asked through the
		 * registry as the signed-in person; only who and which mark is kept, never a note. Null: no order to give (no Team
		 * Roles, refused, no such task, nobody marked yet).
		 */
		public static function role_levels( string $role ): ?array {
			$me = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			$k  = $me . '|' . $role;
			if ( array_key_exists( $k, self::$levels ) ) {
				return self::$levels[ $k ];
			}
			self::$levels[ $k ] = null;
			$task               = 'installer2' === $role ? 'installer' : $role;
			$key                = '';
			foreach ( $me > 0 && function_exists( 'apply_filters' ) ? (array) apply_filters( 'zdz_abilities', array(), array() ) : array() as $a ) {
				if ( '' === $key && is_array( $a ) && $task === ( $a['job_role'] ?? '' ) && empty( $a['retired'] ) ) {
					$key = (string) ( $a['key'] ?? '' );
				}
			}
			if ( '' === $key || ! class_exists( 'ZDZ_Capabilities' ) || ! method_exists( 'ZDZ_Capabilities', 'get' ) || ! ZDZ_Capabilities::get( 'roles.who_can' ) ) {
				return null;
			}
			try {
				$a = ZDZ_Capabilities::invoke( 'roles.who_can', array( 'ability' => $key ) );
			} catch ( \Throwable $e ) {
				$a = null;
			}
			$out = array();
			if ( is_array( $a ) && ! empty( $a['success'] ) && empty( $a['denied'] ) ) {
				foreach ( array( 'learning', 'can' ) as $level ) { // Can last: somebody in both counts as Can
					foreach ( (array) ( $a[ $level ] ?? array() ) as $p ) {
						$id = (int) ( is_array( $p ) ? ( $p['id'] ?? 0 ) : $p );
						if ( $id > 0 ) {
							$out[ $id ] = $level;
						}
					}
				}
			}
			return self::$levels[ $k ] = $out ? $out : null;
		}

		/** The people on the Project's visit, and its day in words: [ ids, day ]. */
		private static function visit_people( string $pid, array $jobs ): array {
			$ids  = array();
			$day  = '';
			$v    = ZJOB_Visits::of( $pid, 'install' );
			$appt = array();
			foreach ( $jobs as $j ) {
				if ( 'cancelled' !== (string) ( $j['status'] ?? '' ) && (int) ( $j['scheduled_appt_id'] ?? 0 ) > 0 ) {
					$appt[] = (int) $j['scheduled_appt_id'];
				}
			}
			foreach ( array_merge( $v ? array( $v ) : array(), array_values( (array) ZJOB_Visits::rows( $appt ) ) ) as $row ) {
				$ids = array_merge( $ids, ZJOB_Visits::people( $row ) );
				$day = '' !== $day ? $day : ZJOB_Visits::when_words( $row['start_utc'] );
			}
			return array( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), $day );
		}

		/**
		 * Each step's suggestions, best first: [ step => [ { user_id, score, why[], level } ] ]. Reads only.
		 *
		 * @param array $ctx 'territories' an answer of ZJOB_Installer_Suggest::ask(); 'roles' => false leaves Team Roles out;
		 *                   'uncut' => true gives every one instead of the first MAX_CANDS
		 */
		public static function candidates( array $project, array $jobs, array $ctx = array() ): array {
			$pid   = (string) $project['id'];
			$roles = self::roles_for( $project, $jobs );
			$ter   = is_array( $ctx['territories'] ?? null ) ? $ctx['territories'] : null;
			$add   = static function ( array &$list, int $uid, int $score, string $why ): void {
				if ( $uid <= 0 ) {
					return;
				}
				$x                  = $list[ $uid ] ?? array( 'user_id' => $uid, 'score' => 0, 'why' => array() );
				$x['score']         = max( $x['score'], $score ) + ( $x['score'] > 0 ? 5 : 0 ); // more than one reason counts a little more
				$x['why']           = in_array( $why, $x['why'], true ) ? $x['why'] : array_merge( $x['why'], array( $why ) );
				$list[ $uid ]       = $x;
			};
			$out   = array_fill_keys( $roles, array() );
			$teams = class_exists( 'ZJOB_Part_Teams' ) ? ZJOB_Part_Teams::of_project( $project, $jobs ) : array();
			$mates = array();

			foreach ( self::codes_on( $project, $jobs ) as $code ) {
				foreach ( self::code_holders( $code ) as $uid ) {
					/* translators: %s: a salesperson's initials */
					$add( $out['seller'], $uid, 100, sprintf( __( 'Holds code %s', 'zorderz' ), $code ) );
				}
			}
			$wrote = array( (int) ( $project['created_by'] ?? 0 ) );
			foreach ( class_exists( 'ZJOB_Part_Sold' ) ? ZJOB_Part_Sold::shown( $pid ) : array() as $row ) {
				$wrote[] = (int) ( $row['created_by'] ?? 0 );
			}
			foreach ( array_unique( $wrote ) as $uid ) {
				$add( $out['seller'], $uid, 90, __( 'Wrote the estimate', 'zorderz' ) );
			}
			foreach ( $jobs as $j ) {
				$add( $out['seller'], (int) ( $j['created_by'] ?? 0 ), 60, __( 'Made a job of it', 'zorderz' ) );
			}

			$c                = array();
			list( $on, $day ) = self::visit_people( $pid, $jobs );
			foreach ( $on as $uid ) {
				/* translators: %s: a day, such as "Fri Nov 27, 2 to 4 PM" */
				$add( $c, $uid, 100, '' !== $day ? sprintf( __( 'On its visit, %s', 'zorderz' ), $day ) : __( 'On its visit', 'zorderz' ) );
			}
			foreach ( $jobs as $j ) {
				if ( 'cancelled' !== (string) ( $j['status'] ?? '' ) ) {
					$add( $c, (int) ( $j['assigned_user_id'] ?? 0 ), 90, sprintf(
						/* translators: %s: a kind of job */
						__( 'Holds the job: %s', 'zorderz' ), function_exists( 'zjob_component_label' ) ? zjob_component_label( (string) ( $j['component'] ?? '' ) ) : (string) ( $j['component'] ?? '' )
					) );
				}
			}
			foreach ( $teams as $t ) {
				foreach ( ZJOB_Part_Teams::members( $t ) as $uid ) {
					$mates[] = $uid;
					/* translators: %s: a team's name */
					$add( $c, $uid, 40, sprintf( __( 'Team: %s', 'zorderz' ), $t['label'] ) );
				}
			}
			foreach ( function_exists( 'get_users' ) ? (array) get_users( array( 'role__in' => array( 'zdz_tech' ), 'fields' => 'ID', 'number' => 30 ) ) : array() as $u ) {
				$add( $c, (int) ( is_object( $u ) ? $u->ID : $u ), 20, __( 'Works in the field', 'zorderz' ) );
			}
			foreach ( array( 'installer', 'installer2' ) as $r ) {
				if ( ! isset( $out[ $r ] ) ) {
					continue;
				}
				$out[ $r ] = $c; // the second one starts from the same people
				$part      = ZJOB_Installer_Suggest::part_for( $ter, $r );
				if ( $part ) {
					$add( $out[ $r ], (int) $part['user_id'], 1000, '' !== $part['why'] ? $part['why'] : __( 'Territories suggests them', 'zorderz' ) );
					foreach ( $part['others'] as $uid ) {
						$add( $out[ $r ], (int) $uid, 30, __( 'Territories: can do it too', 'zorderz' ) );
					}
				}
			}
			$owners = array_intersect( array( 'orderer', 'preparer' ), $roles ) ? ZJOB_My_Next::owners() : array();
			if ( isset( $out['orderer'] ) ) {
				foreach ( class_exists( 'ZJOB_Project_Orders' ) ? ZJOB_Project_Orders::for_project( $pid ) : array() as $o ) {
					foreach ( array( 'placed_by', 'ordered_by' ) as $k ) {
						$add( $out['orderer'], (int) ( $o[ $k ] ?? 0 ), 100, __( 'Placed an order for it', 'zorderz' ) );
					}
				}
				foreach ( $owners['order'] as $uid ) {
					$in = in_array( $uid, $mates, true );
					$add( $out['orderer'], $uid, $in ? 80 : 60, $in ? __( 'Orders materials, and is on the team', 'zorderz' ) : __( 'Orders materials', 'zorderz' ) );
				}
			}
			if ( isset( $out['preparer'] ) ) {
				foreach ( $owners['cut'] as $uid ) {
					$add( $out['preparer'], $uid, 80, __( 'Prepares in the shop', 'zorderz' ) );
				}
			}

			// Only who can take the step, best first. On a Privacy View account's test Project, only the two of it.
			$own  = class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::tested_own( $pid ) : 0;
			$rank = array( 'can' => 0, 'learning' => 1, '' => 2 );
			foreach ( $out as $r => $list ) {
				$list   = array_values( array_filter( $list, static function ( $x ) use ( $r, $own ) {
					return self::eligible( $x['user_id'], $r ) && get_userdata( $x['user_id'] ) && ( 0 === $own || ( $own > 0 && ZJOB_Project_PV_Test::sees_pv( $x['user_id'], $own ) ) );
				} ) );
				$levels = false === ( $ctx['roles'] ?? true ) ? null : self::role_levels( $r );
				$part   = ZJOB_Installer_Suggest::part_for( $ter, $r );
				$first  = (int) ( $part['user_id'] ?? 0 ); // Territories' own rule asked Team Roles already
				foreach ( $list as $i => $x ) {
					$list[ $i ]['level'] = $levels[ $x['user_id'] ] ?? '';
				}
				usort( $list, static function ( $a, $b ) use ( $rank, $first ) {
					return array( $first !== $a['user_id'], $rank[ $a['level'] ], -$a['score'], $a['user_id'] ) <=> array( $first !== $b['user_id'], $rank[ $b['level'] ], -$b['score'], $b['user_id'] );
				} );
				$out[ $r ] = empty( $ctx['uncut'] ) ? array_slice( $list, 0, self::MAX_CANDS ) : $list;
			}
			return $out;
		}

		/* ── what the opened Project shows ──────────────────────────────────────────────────────────────────── */

		private static function name( int $uid ): string {
			return class_exists( 'ZJOB_Projects_Ajax' ) ? ZJOB_Projects_Ajax::person( $uid ) : '';
		}

		/** May this person start a conversation with that one in Messages? */
		private static function can_message( int $viewer, int $uid ): bool {
			return class_exists( 'ZJOB_Notify' ) && ZJOB_Notify::dm_ready( $viewer, $uid );
		}

		/** Everybody else who can take a step, for the admin tier's "Everyone else". */
		private static function everyone(): array {
			$out = array();
			foreach ( class_exists( 'ZDZ_Party' ) ? (array) ZDZ_Party::selectable_people( array( 'include_self' => true ) ) : array() as $p ) {
				$uid = (int) ( $p['id'] ?? 0 );
				if ( self::eligible( $uid, 'installer' ) && count( $out ) < 200 ) {
					$out[] = array( 'user_id' => $uid, 'name' => (string) ( $p['name'] ?? '' ), 'seller' => self::eligible( $uid, 'seller' ) );
				}
			}
			return $out;
		}

		/**
		 * The People block of an opened Project: { roles: [ { role, label, confirmed, candidates[], territories, used_roles,
		 * can_confirm } ], everyone[] }. Null until the table is there. The caller has found that this person may open it.
		 */
		public static function view( array $project, array $jobs, int $viewer ): ?array {
			if ( ! self::ready() ) {
				return null;
			}
			$pid  = (string) $project['id'];
			$conf = self::confirmed( $pid );
			$may  = self::may_confirm( $viewer, $pid, 'installer', $project );
			// Asked only for somebody who may answer it, while a part of the work has nobody yet.
			$ter   = $may && ( empty( $conf['installer'] ) || ( ZJOB_Installer_Suggest::two_parts( $pid ) && empty( $conf['installer2'] ) ) ) ? ZJOB_Installer_Suggest::ask( $project, $jobs, $viewer ) : null;
			$cands = self::candidates( $project, $jobs, array( 'territories' => $ter ) );
			$words = self::labels();
			$who   = static function ( int $uid ) use ( $viewer ): array {
				return array( 'user_id' => $uid, 'name' => self::name( $uid ), 'can_message' => self::can_message( $viewer, $uid ) );
			};
			$out   = array();
			foreach ( $cands as $role => $list ) {
				$cur  = $conf[ $role ] ?? null;
				$part = ZJOB_Installer_Suggest::part_for( $ter, $role );
				$out[] = array(
					'role'        => $role,
					'label'       => $words[ $role ] . ( $part && ! empty( $part['labels'] ) ? " \u{00B7} " . implode( ', ', $part['labels'] ) : '' ),
					'confirmed'   => $cur ? $who( (int) $cur['user_id'] ) + array(
						'by'   => self::name( (int) $cur['by'] ),
						'when' => ZJOB_Visits::day_words( (string) get_date_from_gmt( (string) $cur['at'], 'Y-m-d' ) ),
						'able' => self::still_able( (int) $cur['user_id'], $role, $project ),
					) : null,
					'candidates'  => array_map( static function ( $x ) use ( $who, $role, $project ) {
						return $who( $x['user_id'] ) + array( 'why' => array_slice( $x['why'], 0, 3 ), 'level' => $x['level'], 'can_open' => self::gets_to( $x['user_id'], $role, $project ) );
					}, $list ),
					'territories' => $part && (int) $part['user_id'] > 0 && ! $cur ? array(
						'user_id'  => (int) $part['user_id'],
						'name'     => self::name( (int) $part['user_id'] ),
						'why'      => (string) $part['why'],
						'others'   => array_map( static function ( $uid ) { return array( 'user_id' => (int) $uid, 'name' => self::name( (int) $uid ) ); }, $part['others'] ),
						'can_open' => self::opens( (int) $part['user_id'], $project ), // when not, Yes would be refused: it is not offered
					) : null,
					'used_roles'  => null !== self::role_levels( $role ),
					'can_confirm' => self::may_confirm( $viewer, $pid, $role, $project ),
				);
			}
			return array( 'roles' => $out, 'everyone' => self::is_admin( $viewer ) ? self::everyone() : array() );
		}

		/* ── requests ───────────────────────────────────────────────────────────────────────────────────────── */

		/** The signed-in person and the Project their request names, when they may open it: [ user id, project, jobs ]. Ends the request otherwise. */
		private static function gate(): array {
			check_ajax_referer( ZJOB_NONCE, 'nonce' );
			$actor = (int) get_current_user_id();
			if ( $actor <= 0 || self::is_device( $actor ) ) {
				wp_send_json_error( array( 'message' => __( 'This action is not available on the shared device.', 'zorderz' ) ), 403 );
			}
			if ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() ) {
				wp_send_json_error( array( 'message' => __( 'Not available in Privacy View.', 'zorderz' ) ), 403 );
			}
			if ( class_exists( 'ZDZ_Plugin_API' ) && class_exists( 'ZJOB_Projects_App' ) && ! ZDZ_Plugin_API::user_can_access_app( $actor, ZJOB_Projects_App::APP_ID ) ) {
				wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
			}
			$pid     = isset( $_POST['project_id'] ) ? (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) ) : '';
			$project = '' !== $pid && class_exists( 'Zjob_Project' ) ? Zjob_Project::get( $pid ) : null;
			if ( ! $project || ! Zjob_Project_Visibility::may_view_project( $actor, $project ) ) {
				wp_send_json_error( array( 'message' => __( 'That project is not available.', 'zorderz' ) ), 404 );
			}
			return array( $actor, $project, Zjob_Project::jobs_for( $pid ) );
		}

		/** POST zjob_project_person { nonce, project_id, role, user_id } -> { people: view() }. user_id 0 clears the step. */
		public static function ajax_set(): void {
			list( $actor, $project, $jobs ) = self::gate();
			$role = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
			$uid  = isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
			$r    = self::set( (string) $project['id'], $role, $uid, $actor );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ), array( 'zjob_people_missing' => 404, 'zjob_people_denied' => 403 )[ $r->get_error_code() ] ?? 400 );
			}
			wp_send_json_success( array( 'people' => self::view( $project, $jobs, $actor ) ) );
		}

		/**
		 * POST zjob_people_message { nonce, project_id, user_id } -> { url }: this person's conversation in Messages with
		 * somebody their People block shows. Nothing is sent.
		 */
		public static function ajax_message(): void {
			list( $actor, $project, $jobs ) = self::gate();
			$uid   = isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
			$shown = array();
			foreach ( (array) ( self::view( $project, $jobs, $actor )['roles'] ?? array() ) as $r ) {
				$shown[] = (int) ( $r['confirmed']['user_id'] ?? 0 );
				$shown   = array_merge( $shown, array_column( $r['candidates'], 'user_id' ) );
			}
			if ( $uid <= 0 || ! in_array( $uid, $shown, true ) ) {
				wp_send_json_error( array( 'message' => __( 'That person is not on this project.', 'zorderz' ) ), 400 );
			}
			$url = class_exists( 'ZJOB_Notify' ) ? ZJOB_Notify::dm_url( $actor, $uid ) : '';
			if ( '' === $url ) {
				wp_send_json_error( array( 'message' => __( 'The conversation could not be opened. Open Messages and find them there.', 'zorderz' ) ), 409 );
			}
			wp_send_json_success( array( 'url' => $url ) );
		}
	}
}
