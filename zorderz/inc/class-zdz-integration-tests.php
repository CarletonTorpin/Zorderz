<?php
/**
 * ZDZ_Integration_Tests — Admin-only health check panel.
 *
 * Checks the places where the theme and the apps meet: sign-ins, app screens,
 * the tables and classes one app reads of another, and the home tiles' verbs.
 *
 * Access: WP Admin → Tools → Zorderz Integration Health
 * Runs ONLY when an administrator presses the button — never on page load, never
 * on cron. The button calls a REST route of the theme.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZDZ_Integration_Tests {

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'add_admin_page' ] );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'site_status_tests', [ $this, 'site_health' ] );
	}

	public function add_admin_page() {
		// Under Tools.
		add_management_page(
			'Zorderz Integration Health',
			'Zorderz Integration Health',
			'manage_options',
			'zdz-integration-health-tools',
			[ $this, 'render_page' ]
		);
	}

	public function register_routes() {
		register_rest_route( 'zorderz/v1', '/integration-health', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'run_checks' ],
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		] );
	}

	/* ==================================================================
	 * ADMIN PAGE
	 * ================================================================== */

	public function render_page() {
		?>
		<div class="wrap">
			<h1>Zorderz Integration Health</h1>
			<p>Run all cross-plugin health checks to verify the system is operating correctly after changes.</p>
			<button id="zdz-run-checks" class="button button-primary button-hero">Run All Checks</button>
			<div id="zdz-check-results" style="margin-top:20px"></div>
		</div>
		<script>
		/* Does the host keep copies of the pages customers open? Only a browser can see that: under each kind of address it asks
		   for a page of this check twice, as a visitor (ZDZ_Fresh_Page::probe()). It is another page each time, so the same one
		   again is a copy. Nothing is stored. */
		async function keptCopies() {
			var paths = <?php echo wp_json_encode( class_exists( 'ZDZ_Fresh_Page' ) ? ZDZ_Fresh_Page::PATHS : [] ); ?>;
			var home  = <?php echo wp_json_encode( home_url( '/' ) ); ?>;
			var word  = <?php echo wp_json_encode( class_exists( 'ZDZ_Fresh_Page' ) ? ZDZ_Fresh_Page::PROBE : '' ); ?> + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
			var kept  = [], asked = 0;
			for (var i = 0; i < paths.length; i++) {
				var hit = false, first = '';
				try {
					for (var n = 0; n < 2; n++) {
						/* As a visitor's browser asks: "no-store" in the request would have a cache make a new one. */
						var r = await fetch(home + paths[i] + '/' + word + '/', { credentials: 'omit', redirect: 'manual' });
						var said = r.status === 200 ? await r.text() : '';
						if (said.indexOf('<p>') < 0) { throw new Error('not reached'); }
						hit   = said === first || parseInt(r.headers.get('age') || '0', 10) > 0;
						r.headers.forEach(function(v, k) { if (/cache/.test(k) && /\bhit\b/i.test(v)) { hit = true; } });
						first = said;
					}
					asked++;
				} catch (e) { /* not reached: said below */ }
				if (hit) { kept.push('^/' + paths[i] + '/'); }
			}
			var none = asked < paths.length;
			return {
				name: 'Pages customers open (no kept copies)',
				pass: !kept.length && !none,
				detail: kept.length
					? 'Your host keeps copies of pages that say they must not be kept. For some minutes a customer can read an estimate from before the approval, and a link you turned off still opens. Ask the host to leave these addresses out of its page cache: ' + kept.join(', ')
					: (none ? 'Some of these pages could not be asked for from this browser' : 'Each is made anew every time it is opened')
			};
		}
		document.getElementById('zdz-run-checks').addEventListener('click', async function() {
			this.disabled = true;
			this.textContent = 'Running…';
			var results = document.getElementById('zdz-check-results');
			results.innerHTML = '<p>Running health checks…</p>';

			try {
				var resp = await fetch(
					'<?php echo esc_url( rest_url( ZDZ_REST_NS . '/integration-health' ) ); ?>',
					{ headers: { 'X-WP-Nonce': '<?php echo wp_create_nonce( 'wp_rest' ); ?>' } }
				);
				var data = await resp.json();

				if (data.checks) {
					data.checks.push(await keptCopies());
					var passed = data.checks.filter(function(c) { return c.pass; }).length;
					var total  = data.checks.length;
					var html   = '<h3>' + passed + '/' + total + ' checks passed</h3>';
					html += '<table class="widefat striped"><thead><tr><th>Channel</th><th>Status</th><th>Details</th></tr></thead><tbody>';
					data.checks.forEach(function(c) {
						var icon = c.pass ? '\u2705' : '\u274c';
						html += '<tr><td>' + c.name + '</td><td>' + icon + ' ' + (c.pass ? 'PASS' : 'FAIL') + '</td><td>' + c.detail + '</td></tr>';
					});
					html += '</tbody></table>';
					results.innerHTML = html;
				} else {
					results.innerHTML = '<p style="color:red">Error: ' + (data.message || 'Unknown') + '</p>';
				}
			} catch(e) {
				results.innerHTML = '<p style="color:red">Connection error: ' + e.message + '</p>';
			} finally {
				this.disabled = false;
				this.textContent = 'Run All Checks';
			}
		});
		</script>
		<?php
	}

	/* ==================================================================
	 * REST ENDPOINT — Runs all checks and returns results.
	 * ================================================================== */

	public function run_checks( $request ) {

		$checks = [];
		$checks[] = $this->check_credential_cascade();
		$checks[] = $this->check_plugin_discovery();
		$checks[] = $this->check_cross_db_reads();
		$checks[] = $this->check_bridge_js();
		$checks[] = $this->check_game_embed();
		$checks[] = $this->check_vault_bridge();
		$checks[] = $this->check_prep_receipts();
		$checks[] = $this->check_messaging_preview();
		$checks[] = $this->check_kpi_metrics();
		$checks[] = $this->check_permissions();
		$checks[] = $this->check_pricing_documents();
		$checks[] = $this->check_clock();
		$checks[] = $this->check_stored_files();
		$checks[] = $this->check_php_jit();

		return rest_ensure_response( [ 'checks' => $checks ] );
	}

	/* ==================================================================
	 * INDIVIDUAL CHECK METHODS
	 * All checks are read-only — no external API calls, no data mutations.
	 * ================================================================== */

	private function check_credential_cascade() {
		// The option families the FreshBooks token service keeps in sync (ZDZ_Token_Service).
		$prefixes = [ 'zdz_core_', 'zdz_surveys_', 'zl_' ];
		$found = 0;
		foreach ( $prefixes as $p ) {
			if ( ! empty( get_option( $p . 'fb_access_token', '' ) ) ) {
				$found++;
			}
		}
		// A site that has not connected the billing app has nothing to cascade: that is not a fault.
		if ( 0 === $found && '' === (string) get_option( 'zdz_core_fb_client_id', '' ) ) {
			return [
				'name'   => 'Credential Cascade (FreshBooks)',
				'pass'   => true,
				'detail' => 'The billing app is not connected yet (Zorderz → Credentials): nothing to check',
			];
		}
		return [
			'name'   => 'Credential Cascade (FreshBooks)',
			'pass'   => $found >= 1,
			'detail' => "{$found}/" . count( $prefixes ) . ' prefixes have access tokens',
		];
	}

	private function check_plugin_discovery() {
		$apps  = apply_filters( 'zdz_register_apps', [] );
		$count = count( $apps );
		return [
			'name'   => 'Plugin Discovery (zdz_register_apps)',
			'pass'   => $count >= 1,
			// It counts app screens, not apps: an app that works in the background registers
			// none, and one with two screens registers both, so it rarely equals the bundle's count.
			'detail' => $count >= 1 ? ( 1 === $count ? '1 app screen registered' : "{$count} app screens registered" ) : 'No apps registered: is the Zorderz Apps plugin active?',
		];
	}

	private function check_cross_db_reads() {
		global $wpdb;
		$has_table = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}zdz_survey_leads'" ) !== null;
		return [
			'name'   => 'Cross-Plugin DB (Analytics → Surveys)',
			'pass'   => $has_table,
			'detail' => $has_table ? 'wp_zdz_survey_leads table exists' : 'Table not found',
		];
	}

	private function check_bridge_js() {
		$bridge = file_exists( get_template_directory() . '/assets/js/bridge.js' );
		return [
			'name'   => 'Bridge.js (SPA Navigation)',
			'pass'   => $bridge,
			'detail' => $bridge ? 'bridge.js present' : 'bridge.js MISSING',
		];
	}

	private function check_game_embed() {
		$has_game = class_exists( 'ZG_Scores' );
		return [
			'name'   => 'Game Embed API',
			'pass'   => $has_game,
			'detail' => $has_game ? 'ZG_Scores class available' : 'Game app not active',
		];
	}

	private function check_vault_bridge() {
		$has_bridge = class_exists( 'ZKV_ZANA_Bridge' );
		$has_methods = $has_bridge
			&& method_exists( 'ZKV_ZANA_Bridge', 'get_inventory' )
			&& method_exists( 'ZKV_ZANA_Bridge', 'get_context' );
		return [
			'name'   => 'Knowledge Vault Bridge',
			'pass'   => $has_bridge && $has_methods,
			'detail' => $has_bridge
				? ( $has_methods ? 'Bridge active, get_inventory + get_context available' : 'Bridge active but missing expected methods' )
				: 'ZKV_ZANA_Bridge class not found',
		];
	}

	private function check_prep_receipts() {
		$prep     = class_exists( 'ZPREP_App' );
		$receipts = class_exists( 'ZRCPT_App' );
		return [
			'name'   => 'Prep → Receipts Handoff',
			'pass'   => $prep && $receipts,
			'detail' => 'Prep: ' . ( $prep ? "✓" : "✗" ) . ', Receipts: ' . ( $receipts ? "✓" : "✗" ),
		];
	}

	private function check_messaging_preview() {
		// Messaging reads estimate and invoice cards through the Estimates app's document reader first,
		// and only without it through a freshbooks-preview REST route (see apps/messaging/app.php).
		$has_reader = has_filter( 'zdz_fb_document_for_viewer' );
		$has_route  = false;
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			if ( strpos( $route, 'freshbooks-preview' ) !== false ) {
				$has_route = true;
				break;
			}
		}
		if ( $has_reader ) {
			$detail = 'Estimates document reader registered';
		} elseif ( $has_route ) {
			$detail = 'freshbooks-preview REST route registered';
		} else {
			$detail = 'No document reader: #NNNNN chips in Messages show their number only (is the Estimates app active?)';
		}
		return [
			'name'   => 'Messaging → document cards',
			'pass'   => $has_reader || $has_route,
			'detail' => $detail,
		];
	}

	private function check_kpi_metrics() {
		// The home tiles read their owners' verbs (ZDZ_KPI_Metrics).
		$verbs   = array( 'ledger.home_figures', 'survey.counts' );
		$missing = array();
		foreach ( $verbs as $v ) {
			if ( ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( $v ) ) {
				$missing[] = $v;
			}
		}
		return [
			'name'   => 'Home tiles\' read verbs',
			'pass'   => ! $missing,
			'detail' => $missing ? 'not registered: ' . implode( ', ', $missing ) : implode( ', ', $verbs ) . ' registered',
		];
	}

	private function check_permissions() {
		$has_class = class_exists( 'ZDZ_Data_Permissions' );
		if ( ! $has_class ) {
			return [
				'name'   => 'Permission System',
				'pass'   => false,
				'detail' => 'ZDZ_Data_Permissions class not found: the theme is not fully loaded',
			];
		}
		$user_id     = get_current_user_id();
		$can_revenue = ZDZ_Data_Permissions::can( $user_id, 'view_company_revenue' );
		return [
			'name'   => 'Permission System',
			'pass'   => true,
			'detail' => 'ZDZ_Data_Permissions active. Admin view_company_revenue: ' . ( $can_revenue ? 'allowed' : 'denied' ),
		];
	}

	/** The Business Profile's time zone and WordPress's own are one: with two, "today" is another day in half of the apps. */
	private function check_clock() {
		$known = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'same_clock' );
		$own   = $known ? (string) ZDZ_Business_Profile::get( 'locale.timezone', '' ) : '';
		$pass  = ! $known || ZDZ_Business_Profile::same_clock();
		if ( class_exists( 'ZDZ_Site_Clock' ) && ZDZ_Site_Clock::unset_yet() ) {
			return [
				'name'   => 'One clock (time zone)',
				'pass'   => false,
				'detail' => 'Nobody has set the time zone, so every app goes by UTC, where it is ' . esc_html( gmdate( 'H:i' ) ) . ' now: choose yours under WordPress → Settings → General → Timezone',
			];
		}
		return [
			'name'   => 'One clock (time zone)',
			'pass'   => $pass,
			'detail' => $pass
				? 'Every app goes by ' . esc_html( function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC' )
				: 'The Business Profile says ' . esc_html( $own ) . ' and WordPress says ' . esc_html( wp_timezone_string() ) . ': tick the box under Zorderz → Business Profile → Locale → Timezone and save',
		];
	}

	/** PHP's JIT in the mode that gives wrong answers (php-jit.php). The server's setting counts, also where Zorderz switched it off for itself. */
	private function check_php_jit() {
		$says = class_exists( 'ZDZ_PHP_Jit' ) ? ZDZ_PHP_Jit::in_words() : [ true, 'Not looked at' ];
		return [
			'name'   => 'PHP speed setting (JIT)',
			'pass'   => $says[0],
			'detail' => esc_html( $says[1] ),
		];
	}

	/** The same in WordPress' own Site Health, which an administrator sees without pressing anything here. */
	public function site_health( $tests ) {
		if ( is_array( $tests ) && class_exists( 'ZDZ_PHP_Jit' ) ) {
			$tests['direct']['zdz_php_jit'] = [ 'label' => 'Zorderz: PHP speed setting (JIT)', 'test' => [ $this, 'site_health_result' ] ];
		}
		return $tests;
	}

	/** @param array|null $state null: this server's (ZDZ_PHP_Jit::state()) */
	public function site_health_result( $state = null ) {
		$state = is_array( $state ) ? $state : ZDZ_PHP_Jit::state();
		$says  = ZDZ_PHP_Jit::in_words( $state );
		return [
			'label'       => $says[0] ? 'PHP\'s JIT is off or in a mode that gives right answers' : 'PHP\'s JIT runs in a mode that can give wrong answers',
			'status'      => $says[0] ? 'good' : ( $state['quiet'] ? 'recommended' : 'critical' ),
			'badge'       => [ 'label' => 'Security', 'color' => $says[0] ? 'blue' : ( $state['quiet'] ? 'orange' : 'red' ) ],
			'description' => '<p>' . esc_html( $says[1] ) . ( $says[0] ? '.' : '' ) . '</p>',
			'actions'     => '',
			'test'        => 'zdz_php_jit',
		];
	}

	/** Who opens a stored file: what the last "Check the rule" saw. Off is how WordPress comes, and no fault. */
	private function check_stored_files() {
		$known = class_exists( 'ZDZ_File_Rule' );
		$says  = $known ? ZDZ_File_Rule::in_words( ZDZ_File_Rule::state() ) : array( '', true );
		return [
			'name'   => 'Stored files (who opens them)',
			'pass'   => (bool) $says[1],
			'detail' => esc_html( '' !== $says[0] ? $says[0] : 'Not looked at yet: a stored file opens for whoever has its address, unless your server has the rule' ) . ' (Zorderz → Settings, Who opens a stored file)',
		];
	}

	private function check_pricing_documents() {
		$has_bridge = class_exists( 'ZKV_Bridge' );
		if ( ! $has_bridge ) {
			return [
				'name'   => 'Pricing documents (Knowledge Vault)',
				'pass'   => false,
				'detail' => 'ZKV_Bridge class not found: is the Knowledge Vault app active?',
			];
		}
		$pricing  = ZKV_Bridge::get_pricing_context();
		$has_docs = ! empty( $pricing['doc_ids'] );
		$detail   = 'ZKV_Bridge active. ';

		if ( ! $has_docs ) {
			$detail .= 'No docs designated yet';
		} else {
			$detail .= count( $pricing['doc_ids'] ) . ' pricing authority docs';

			// Verify content chunks exist for each pricing doc.
			global $wpdb;
			$chunk_warnings = array();
			foreach ( $pricing['doc_ids'] as $doc_id ) {
				$chunk_count = $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}zkv_chunks WHERE document_id = %d",
					$doc_id
				) );
				if ( (int) $chunk_count === 0 ) {
					$chunk_warnings[] = "doc #{$doc_id} has 0 chunks";
				} else {
					$detail .= " (#{$doc_id}: {$chunk_count} chunks)";
				}
			}
			if ( ! empty( $chunk_warnings ) ) {
				return [
					'name'   => 'Pricing documents (Knowledge Vault)',
					'pass'   => false,
					'detail' => $detail . ' ⚠️ ' . implode( ', ', $chunk_warnings )
						. '. Index these documents again: the assistant cannot read a price table that has no chunks.',
				];
			}
		}

		return [
			'name'   => 'Pricing documents (Knowledge Vault)',
			'pass'   => true,
			'detail' => $detail,
		];
	}
}

// Starts itself.
new ZDZ_Integration_Tests();
