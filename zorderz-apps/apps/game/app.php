<?php
/**
 * Plugin Name: Zorderz Game
 * Description: A casual block-breaker for the dashboard: an optional tile with a leaderboard. It calls no outside service, runs no background job, and holds no business data.
 * Version:     1.7.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * ── What this is ──────────────────────────────────────────────────────
 * A block-breaker drawn on an HTML canvas (the engine is assets/js/game.js), offered as an
 * optional tile. High scores live in one small table (one row per user: their personal
 * best) and are shown as a leaderboard.
 *
 * The first game opens with a plain block wall; a site can greet people with its own
 * pattern through the `zg_first_pattern` filter (an array of row strings, 8 columns each).
 * Level 2 is the player's own first initial, when the pixel font has that letter. Every
 * other level is a random pattern.
 *
 * ── Architecture ──────────────────────────────────────────────────────
 * PREFIX:  zg_
 * CLASS:   ZG_Scores (persistence); the tile itself is registered below
 * TABLE:   wp_zg_game_scores (user_id, score, level, pattern, created_at)
 * REST:    ZDZ_REST_NS/game-scores  (GET leaderboard, GET /me, POST submit)
 * NONCE:   wp_rest (X-WP-Nonce)
 * THEME:   registers via the `zdz_register_apps` filter on after_setup_theme
 *          (Zorderz\Widget_App_Interface). The theme publishes the
 *          --zdz-game-max-h scale-to-fit budget for data-app-id="game"; the
 *          engine reads it. Without a compatible theme the app does not register.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZG_VERSION', '1.7.0' );
define( 'ZG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ZG_DB_VERSION', '1.0.0' );

zdz_app_file( ZG_PLUGIN_DIR . 'includes/class-zg-scores.php' );


/* ═══════════════════════════════════════════════════════════════════════════
 * ACTIVATION — DB SCHEMA
 * ═══════════════════════════════════════════════════════════════════════════
 * Exposed to the bundle via the manifest ( 'activate' => 'zg_activate' ), and
 * self-healed on plugins_loaded below so the table exists even when the module
 * is added to an already-active bundle. dbDelta is idempotent — safe to re-run.
 */
function zg_activate() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = $wpdb->prefix . 'zg_game_scores';
	$charset = $wpdb->get_charset_collate();

	dbDelta( "CREATE TABLE {$table} (
		id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		user_id BIGINT(20) UNSIGNED NOT NULL,
		score INT(10) UNSIGNED NOT NULL DEFAULT 0,
		level INT(10) UNSIGNED NOT NULL DEFAULT 1,
		pattern VARCHAR(32) NOT NULL DEFAULT 'wall',
		created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY (id),
		KEY idx_user_score (user_id, score DESC),
		KEY idx_leaderboard (score DESC, created_at ASC)
	) {$charset};" );

	update_option( 'zg_db_version', ZG_DB_VERSION );
}

/**
 * Self-heal: create/upgrade the table on load if it isn't at the current
 * version. Runs before after_setup_theme so the schema is ready for the first
 * score submission. Cheap: a single option read on the fast path.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'zg_db_version' ) !== ZG_DB_VERSION ) {
			zg_activate();
		}
	},
	5
);


/* ═══════════════════════════════════════════════════════════════════════════
 * REST API — ZDZ_REST_NS/game-scores
 * ═══════════════════════════════════════════════════════════════════════════
 * Every route lives under the theme's single ZDZ_REST_NS constant (= zorderz/v1)
 * so the namespace is never typed twice. If the theme (which defines the
 * constant) isn't present, the routes decline to register rather than fatal.
 */
add_action(
	'rest_api_init',
	function () {
		if ( ! defined( 'ZDZ_REST_NS' ) || ! class_exists( 'ZG_Scores' ) ) {
			return;
		}

		// /game-scores — GET leaderboard (top 10, one best per user) + POST a score.
		register_rest_route(
			ZDZ_REST_NS,
			'/game-scores',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function ( \WP_REST_Request $req ) {
						return ZG_Scores::get_leaderboard( 10 );
					},
					'permission_callback' => function () {
						return current_user_can( 'read' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'zg_rest_submit_score',
					'permission_callback' => function () {
						return current_user_can( 'read' );
					},
				),
			)
		);

		// /game-scores/me — the current user's single best score.
		register_rest_route(
			ZDZ_REST_NS,
			'/game-scores/me',
			array(
				'methods'             => 'GET',
				'callback'            => function ( \WP_REST_Request $req ) {
					return ZG_Scores::get_user_scores( get_current_user_id() );
				},
				'permission_callback' => function () {
					return current_user_can( 'read' );
				},
			)
		);
	}
);

/**
 * POST /game-scores callback. Server-authoritative: the client proposes a
 * score; persistence only keeps it when it beats the stored personal best.
 */
function zg_rest_submit_score( \WP_REST_Request $req ) {
	$score   = absint( $req->get_param( 'score' ) );
	$level   = absint( $req->get_param( 'level' ) );
	$pattern = sanitize_text_field( (string) ( $req->get_param( 'pattern' ) ?: 'wall' ) );

	if ( $score < 1 ) {
		return new \WP_Error( 'invalid_score', 'Score must be positive.', array( 'status' => 400 ) );
	}

	$result = ZG_Scores::submit_score( get_current_user_id(), $score, $level, $pattern );

	return array(
		'success'  => true,
		'score_id' => $result['id'],
		'is_pb'    => $result['is_personal_best'],
		'rank'     => $result['rank'],
	);
}


/* ═══════════════════════════════════════════════════════════════════════════
 * THEME INTEGRATION — DASHBOARD APP TILE
 * ═══════════════════════════════════════════════════════════════════════════
 * The theme's interfaces aren't defined until after_setup_theme (WordPress loads
 * plugins before themes), so registration is deferred here. Tier-2 inline widget
 * only — the theme (2.x) always provides Widget_App_Interface.
 */
add_action( 'after_setup_theme', function () {

	if ( ! interface_exists( '\\Zorderz\\Widget_App_Interface' ) ) {
		return; // No compatible theme — decline rather than fail.
	}

	$app = new class implements \Zorderz\Widget_App_Interface {

		public function get_config(): array {
			return array(
				'id'          => 'game',
				'nm'          => 'Game',
				'name'        => 'Game',
				'icon'        => 'gamepad-2',
				'cat'         => 'Tools',
				'cc'          => '#CC79A7',
				'desc'        => 'Casual block-breaker game.',
				'description' => 'Casual block-breaker game.',
				// The roles this tile is offered to: everybody, the shared device
				// included. Who really has it is decided per user (`zdz_allowed_apps`,
				// resolved in ZDZ_Plugin_API).
				'roles'       => array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech', 'zdz_general' ),
				'bridge_type' => 'inline_widget',
				'admin_url'   => '', // frontend-only; no WP Admin page.
			);
		}

		public function render_mobile_view( int $user_id ): void {
			$this->render_inline( $user_id );
		}

		public function render_dashboard_widget( int $user_id ): ?string {
			ob_start();
			$this->render_inline( $user_id );
			return ob_get_clean();
		}

		private function render_inline( int $user_id ): void {
			wp_enqueue_style( 'zg-game-css', ZG_PLUGIN_URL . 'assets/css/game.css', array(), ZG_VERSION );
			wp_enqueue_script( 'zg-game-js', ZG_PLUGIN_URL . 'assets/js/game.js', array(), ZG_VERSION, true );

			$user     = get_userdata( $user_id );
			$rest_url = defined( 'ZDZ_REST_NS' ) ? esc_url_raw( rest_url( ZDZ_REST_NS . '/game-scores' ) ) : '';

			wp_localize_script(
				'zg-game-js',
				'zgGameData',
				array(
					'restUrl'   => $rest_url,
					'restNonce' => wp_create_nonce( 'wp_rest' ),
					'userId'    => $user_id,
					// Used only to draw the player's own initial on level 2.
					'userName'  => $user ? $user->display_name : '',
					'version'   => ZG_VERSION,
					// A site's own pattern for a person's first game: an array of row
					// strings (8 columns each). null: the built-in wall.
					'firstPattern' => apply_filters( 'zg_first_pattern', null ),
				)
			);
			?>
			<div class="zg-wrap" id="zg-game-root">
				<div class="zg-tabs">
					<button class="zg-tab zg-tab--active" data-tab="game">Game</button>
					<button class="zg-tab" data-tab="scores">High scores</button>
				</div>
				<div class="zg-panel zg-panel--game" id="zg-panel-game">
					<div class="zg-hud" id="zg-hud">
						<span id="zg-hud-score">0</span>
						<span id="zg-hud-level">Lvl 1</span>
					</div>
					<div class="zg-canvas-wrap" id="zg-canvas-wrap">
						<canvas id="zg-canvas"></canvas>
					</div>
				</div>
				<div class="zg-panel zg-panel--scores" id="zg-panel-scores" style="display:none">
					<table class="zg-scores-table">
						<thead>
							<tr><th>#</th><th>Player</th><th>Score</th><th>Date</th></tr>
						</thead>
						<tbody id="zg-scores-body"></tbody>
					</table>
				</div>
			</div>
			<?php
		}
	};

	add_filter( 'zdz_register_apps', function ( $apps ) use ( $app ) {
		$apps['game'] = $app;
		return $apps;
	} );
} );
