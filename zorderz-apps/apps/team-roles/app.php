<?php
/**
 * Module: Zorderz - Team Roles
 * Description: What each person on the team can and can't do. A grid of people down the side and
 *   abilities across the top: each catalog item with Sell, Install and Repair, plus the site
 *   conditions, tasks and kinds of work the business adds. Each cell is Can, Learning, Can't or
 *   not marked, with an optional note and "since" date. Beside it, the company's vehicles and
 *   trailers, who each is assigned to and who may take which. Other apps ask one question, "can
 *   this person do this?", and get the answer with the reason. The admin tier edits; everyone sees
 *   their own row; a crew lead sees their crew. Every change is kept.
 * Version:     1.2.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin. It
 * registers with the theme through the `zdz_register_apps` filter on after_setup_theme and
 * declines cleanly when the theme is absent.
 *
 * CORE-SERVICE BINDINGS
 *   - Items       : ZDZ_Item_Engine (the business's own catalog). Team Roles never ships an item.
 *   - Kinds of work: ZJOB_Project_Types (the Jobs app), configured by the business.
 *   - Tiers       : ZDZ_Capabilities::tier_of (the admin tier edits).
 *   - Crews       : ZDZ_Hierarchy::can_oversee (a crew lead reads their crew).
 *   - Colours     : ZDZ_Person_Color (initials and tone on each row).
 *   - Chat verb   : roles.who_can on `zdz_register_capabilities` (a read).
 *   - Privacy View: ZDZ_Privacy_View. Closed to such an account until an administrator opens it on
 *                   the app's settings page; then read only, as counts, with test vehicles of its own
 *                   (ZRO_Privacy_View).
 *
 * DENY BY DEFAULT
 *   An unknown person, an unknown item or ability, an item asked without saying sell / install /
 *   repair, a retired ability, the shared device, and a cell nobody marked all answer
 *   can = false. So does a vehicle that is unknown, off the list or someone else's, or that nothing
 *   says a person may take. The answer for a person is read from that person's own row only.
 *
 * It starts without abilities, items, vehicles, or marks. The business adds abilities and
 * vehicles on the page; items come from the catalog. An Identity Pack writes vehicles (org.yml) and
 * people's marks (parties.yml).
 *
 * @package Zorderz\TeamRoles
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZRO_VERSION', '1.2.0' );
define( 'ZRO_DB_VERSION', '1.0.0' );
define( 'ZRO_APP_ID', 'team-roles' );
define( 'ZRO_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZRO_URL', plugin_dir_url( __FILE__ ) );

zdz_app_file( ZRO_DIR . 'includes/class-zro-db.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-abilities.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-roles.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-vehicles.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-migrate.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-rest.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-bridge.php' );
require_once ZRO_DIR . 'includes/functions-zro-people.php';
zdz_app_file( ZRO_DIR . 'includes/class-zro-abilities-pack.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-vehicles-pack.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-pack.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-script-words.php' );
zdz_app_file( ZRO_DIR . 'includes/class-zro-privacy-view.php' );

/** In an Identity Pack: org.yml, the company's vehicles; parties.yml, people's marks. */
add_filter( 'zdz_identity_pack_consumers', array( 'ZRO_Pack', 'register' ) );

/** What an account in Privacy View may have of this app is told to the platform as the file loads: its gate asks before any app boots. */
ZRO_Privacy_View::boot();

/**
 * Activation (called by the bundle activator through the manifest). Creates the two tables.
 * Nothing is seeded: the business adds its abilities on the page.
 */
function zro_activate() {
	ZRO_DB::create_tables();
	update_option( 'zro_db_version', ZRO_DB_VERSION, false );
}

/** Deactivation: nothing scheduled, nothing to tear down. */
function zro_deactivate() {}

/**
 * Everyone on staff holds Team Roles (each sees their own row), through the platform's ADD-only
 * per-person grant: it comes after Safe Mode and the per-person deny list, so an admin can still
 * take it away from one person in User Management.
 */
add_filter(
	'zdz_extra_allowed_apps',
	function ( $apps, $user_id = 0 ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( ! in_array( ZRO_APP_ID, $apps, true ) && zro_is_team_member( (int) $user_id ) ) {
			$apps[] = ZRO_APP_ID;
		}
		return $apps;
	},
	10,
	2
);

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'zro_db_version' ) !== ZRO_DB_VERSION ) {
			zro_activate(); // an app replaced by upload is not re-activated
		}
		ZRO_Roles::init();
		ZRO_Vehicles::init();
		ZRO_REST::init();
		ZRO_Bridge::init();
	},
	20
);

/** The grid lives in the app; wp-admin shows what is stored and how other apps ask. */
add_action(
	'admin_menu',
	function () {
		$parent = menu_page_url( 'zdz-core-settings', false ) ? 'zdz-core-settings' : 'options-general.php';
		add_submenu_page( $parent, __( 'Team Roles', 'zorderz' ), __( 'Team Roles', 'zorderz' ), 'manage_options', 'zro-settings', 'zro_admin_page' );
	},
	40
);

/** The one setting on that page: whether accounts in Privacy View may see Team Roles (off by default). */
add_action(
	'admin_init',
	function () {
		register_setting(
			'zro_settings_group',
			ZRO_Privacy_View::MODE_OPTION,
			array(
				'type'              => 'string',
				'default'           => 'off',
				'sanitize_callback' => array( 'ZRO_Privacy_View', 'clean_mode' ),
			)
		);
	}
);

function zro_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$st = ZRO_DB::stats();
	$ab = ZRO_Abilities::all( true );
	$on = count( array_filter( $ab, function ( $a ) { return empty( $a['retired'] ); } ) );
	$mv = ZRO_Migrate::done();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Team Roles', 'zorderz' ); ?></h1>
		<?php settings_errors(); // "Settings saved.", or why something was not ?>
		<p><?php esc_html_e( 'The grid is in the app. Open Team Roles, tap a box, then tap Can, Learning or Can\'t: it saves at once, with Undo in the message. Abilities are added, renamed and retired there too; items come from the catalog.', 'zorderz' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Open the app', 'zorderz' ); ?></a></p>
		<p><strong><?php esc_html_e( 'Items:', 'zorderz' ); ?></strong>
			<?php
			echo esc_html( sprintf(
				/* translators: %d: number of catalog items */
				__( '%d catalog items, each with Sell, Install and Repair.', 'zorderz' ),
				count( ZRO_Abilities::items() )
			) );
			echo ' ';
			if ( $mv ) {
				echo esc_html( sprintf(
					/* translators: 1: date, 2: number of cells */
					__( 'The marks for kinds of work were moved into items on %1$s (%2$d cells).', 'zorderz' ),
					substr( (string) $mv['at'], 0, 10 ),
					(int) $mv['cells']
				) );
			} elseif ( ZRO_Migrate::needed() ) {
				esc_html_e( 'There are marks for kinds of work that can be moved into items: open Team Roles as an administrator.', 'zorderz' );
			}
			?>
		</p>
		<p><strong><?php esc_html_e( 'Stored:', 'zorderz' ); ?></strong>
			<?php
			echo esc_html( sprintf(
				/* translators: 1: abilities in use, 2: retired, 3: answers, 4: people, 5: history rows */
				__( '%1$d abilities in use (%2$d retired), %3$d answers for %4$d people, %5$d changes in the history.', 'zorderz' ),
				$on,
				count( $ab ) - $on,
				(int) $st['answers'],
				(int) $st['people'],
				(int) $st['history']
			) );
			?>
		</p>
		<p><strong><?php esc_html_e( 'Vehicles:', 'zorderz' ); ?></strong>
			<?php
			$vs = count( ZRO_Vehicles::all() );
			echo esc_html( $vs
				/* translators: 1: vehicles on the list, 2: how many of them are in use */
				? sprintf( _n( '%1$d vehicle or trailer on the list (%2$d in use).', '%1$d vehicles and trailers on the list (%2$d in use).', $vs, 'zorderz' ), $vs, count( ZRO_Vehicles::all( true ) ) )
				: __( 'None yet. Add them in the app, under Vehicles.', 'zorderz' ) );
			?>
		</p>
		<details style="margin:1em 0"><summary><?php esc_html_e( 'For a programmer: what other apps can ask', 'zorderz' ); ?></summary><p>
			<code>zdz_person_can( $user_id, 'item-id__install' )</code>,
			<code>zdz_person_can( $user_id, 'vehicle:key' )</code>,
			<code>apply_filters( 'zdz_company_vehicles', null, array( 'kind' =&gt; 'trailer', 'for' =&gt; $user_id ) )</code>,
			<code>apply_filters( 'zdz_people_who_can', null, $key, array( 'learning' => true ) )</code>,
			<code>apply_filters( 'zdz_abilities', null )</code>,
			<code>apply_filters( 'zdz_team_roles_in_use', null )</code>;
			<?php esc_html_e( 'chat verb', 'zorderz' ); ?> <code>roles.who_can</code>.
		</p></details>
		<h2><?php esc_html_e( 'Privacy View', 'zorderz' ); ?></h2>
		<form method="post" action="options.php">
			<?php settings_fields( 'zro_settings_group' ); ?>
			<p>
				<label for="zro-pv-mode"><?php esc_html_e( 'Team Roles in Privacy View', 'zorderz' ); ?></label>
				<select id="zro-pv-mode" name="<?php echo esc_attr( ZRO_Privacy_View::MODE_OPTION ); ?>">
					<option value="off" <?php selected( ! ZRO_Privacy_View::open() ); ?>><?php esc_html_e( 'Off', 'zorderz' ); ?></option>
					<option value="on" <?php selected( ZRO_Privacy_View::open() ); ?>><?php esc_html_e( 'Read only, as counts', 'zorderz' ); ?></option>
				</select>
			</p>
			<p class="description" style="max-width:700px;">
				<?php
				echo esc_html( sprintf(
					/* translators: 1: the fewest other people counts are given for, 2: how many test vehicles an account may keep */
					__( 'Whether an account in Privacy View may open Team Roles. It then sees how many people can do each thing, counted once a week, never which person: the rows are made up and mixed again for every look, with no names, notes or dates, and no counts at all for a team of fewer than %1$d other people. It sees the company\'s vehicles, never who has one, and may keep up to %2$d test vehicles of its own that nobody else sees. It can change nothing else.', 'zorderz' ),
					ZRO_Privacy_View::MIN_OTHERS,
					ZRO_Privacy_View::MAX
				) );
				?>
			</p>
			<?php submit_button( __( 'Save', 'zorderz' ) ); ?>
		</form>
	</div>
	<?php
}

/** The dashboard app (theme interface — after_setup_theme). */
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			return; // degrade gracefully on a missing or older theme
		}
		zdz_app_file( ZRO_DIR . 'includes/class-zro-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				if ( class_exists( 'ZRO_App' ) ) {
					$apps[ ZRO_APP_ID ] = new ZRO_App();
				}
				return $apps;
			}
		);
	},
	20
);

/** Loads the app's script and style once, with what the page needs to know. */
function zro_enqueue_app( $user_id ) {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	$ver  = function ( $rel ) {
		$m = @filemtime( ZRO_DIR . $rel );
		return $m ? ZRO_VERSION . '.' . $m : ZRO_VERSION;
	};
	wp_enqueue_style( 'zro-app', ZRO_URL . 'assets/app.css', array(), $ver( 'assets/app.css' ) );
	$deps = ( wp_script_is( 'zdz-kit-js', 'registered' ) || wp_script_is( 'zdz-kit-js', 'enqueued' ) ) ? array( 'zdz-kit-js' ) : array();
	wp_enqueue_script( 'zro-vehicles', ZRO_URL . 'assets/vehicles.js', $deps, $ver( 'assets/vehicles.js' ), true );
	ZRO_Script_Words::send( 'zro-vehicles' );
	wp_enqueue_script( 'zro-app', ZRO_URL . 'assets/app.js', array_merge( $deps, array( 'zro-vehicles' ) ), $ver( 'assets/app.js' ), true );
	if ( zro_is_privacy_view( $user_id ) ) {
		// An account in Privacy View: its three requests and their fields; no REST path, no id, no admin flag.
		wp_localize_script(
			'zro-app',
			'ZRO_CONFIG',
			array(
				'pv'      => '1',
				'appId'   => ZRO_APP_ID,
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( ZRO_Privacy_View::NONCE ),
				'fields'  => ZRO_Privacy_View::FIELDS,
				'version' => ZRO_VERSION,
				'userId'  => 0,
				'isAdmin' => '',
				'today'   => current_time( 'Y-m-d' ),
			)
		);
		return;
	}
	wp_localize_script(
		'zro-app',
		'ZRO_CONFIG',
		array(
			'appId'    => ZRO_APP_ID,
			'restPath' => ZRO_REST::ns() . ZRO_REST::BASE . '/',
			'version'  => ZRO_VERSION,
			'userId'   => (int) $user_id,
			'isAdmin'  => zro_user_is_admin( $user_id ) ? '1' : '',
			'today'    => current_time( 'Y-m-d' ),
		)
	);
}

