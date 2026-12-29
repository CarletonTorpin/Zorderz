<?php
/**
 * Plugin Name: Zorderz Invoice Creator
 * Description: Optional (beta) invoicing app: create a pay-by-card invoice, take payment through a Stripe account, and optionally append the pay link to a FreshBooks invoice. A platform fee can be retained through Stripe Connect; it is off until an administrator sets one.
 * Version: 0.3.0-beta
 * Author: Zorderz
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * ── What this is ──────────────────────────────────────────────────────
 * A self-contained invoicing module for the Zorderz apps bundle. An admin
 * creates an invoice; the customer opens a hosted pay page (/pay/<token>) and
 * pays by card via a Stripe account; a webhook marks the invoice paid and
 * emails a receipt. When a FreshBooks connection is configured, the pay link is
 * added to the FreshBooks invoice whose number was typed, as one more line.
 * Refunds and a CSV export round it out. It registers a dashboard tile through
 * the theme's `zdz_register_apps` filter and defers all work past plugin load.
 *
 *   ZIC_Links           a new pay link, and the invoice it is for
 *   ZIC_Payment_Engine  the one payment of an invoice, and what has come in
 *   ZIC_Refunds         giving money back
 *   ZIC_Said            what a press has to say, until somebody has read it
 *   ZIC_FreshBooks      the invoice in the billing system
 *   ZIC_Stripe          the card service
 *   ZIC_Words           the business's own words in the receipt email and on the thank-you page
 *
 * ── What the business sets ────────────────────────────────────────────
 *   - Platform fee (%): 0 is off. Taken as a Stripe Connect application fee, and
 *     only when a connected account is set.
 *   - Thank-you / return URL: where a customer goes after paying. Blank shows the
 *     thank-you page of this site.
 *   - Connected account: optional. Without one a payment is a plain charge on the
 *     site's own Stripe account, and no platform fee is possible.
 *   - FreshBooks: this app has a connection of its own and refreshes its own
 *     tokens. FreshBooks refresh tokens work once, so two connections that shared
 *     one would lock each other out.
 * Invoices, payments, and credentials come only from what an administrator enters;
 * activation creates the tables and nothing in them.
 *
 * ── Architecture ──────────────────────────────────────────────────────
 * PREFIX:  zic_  ·  CLASSES: ZIC_* (module-local, not theme services)
 * TABLES:  wp_zic_invoices, wp_zic_payments, wp_zic_webhook_events
 * REST:    ZDZ_REST_NS/invoicing/webhook, ZDZ_REST_NS/invoicing/payment-intent
 * ROUTE:   /pay/<token>  (hosted pay page + on-site thank-you)
 * THEME:   registers via `zdz_register_apps` (Zorderz\Widget_App_Interface) on
 *          after_setup_theme; declines to register when the theme is absent.
 *
 * Kill switch: define('ZIC_DISABLE', true) in wp-config.php to load nothing.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// Kill switch (optional/beta module). Returning from the included file leaves
// the rest of the bundle untouched.
if ( defined( 'ZIC_DISABLE' ) && ZIC_DISABLE ) {
	return;
}

define( 'ZIC_VERSION', '0.3.0-beta' );
define( 'ZIC_DB_VERSION', '1.1.0' );
define( 'ZIC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZIC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// The platform fee until an administrator sets one (option `zic_platform_fee_percent`): 0 percent, off.
define( 'ZIC_DEFAULT_PLATFORM_FEE_PERCENT', 0 );

/* ── Small helpers ──────────────────────────────────────────────────── */

if ( ! function_exists( 'zic_log' ) ) {
	function zic_log( $msg ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[ZIC] ' . ( is_string( $msg ) ? $msg : print_r( $msg, true ) ) );
		}
	}
}

if ( ! function_exists( 'zic_safe' ) ) {
	/** Wrap a callable so a throw is logged rather than fatal (beta safety). */
	function zic_safe( $callable ) {
		return function () use ( $callable ) {
			$args = func_get_args();
			try {
				return call_user_func_array( $callable, $args );
			} catch ( \Throwable $e ) {
				zic_log( 'safe-catch: ' . $e->getMessage() );
				return null;
			}
		};
	}
}

/**
 * The platform-fee rate as a fraction (0.02 for 2%), from the settings; 0 when none is set.
 * Clamped to [0, 1] so a mis-entered value can never exceed 100%.
 */
function zic_platform_fee_rate() {
	$percent = (float) get_option( 'zic_platform_fee_percent', ZIC_DEFAULT_PLATFORM_FEE_PERCENT );
	if ( $percent < 0 ) {
		$percent = 0.0;
	}
	if ( $percent > 100 ) {
		$percent = 100.0;
	}
	return $percent / 100;
}

/** Where a customer goes after paying, as the business set it (it may be on another host); '' for the thank-you page of this site. */
function zic_thanks_url(): string {
	$url = trim( (string) get_option( 'zic_return_url', '' ) );
	return 1 === preg_match( '#\Ahttps?://#i', $url ) ? (string) esc_url_raw( $url ) : '';
}

/* ── Load module classes ────────────────────────────────────────────── */

$zic_includes = array(
	'includes/class-zic-db.php',
	'includes/class-zic-money.php',
	'includes/class-zic-stripe.php',
	'includes/class-zic-freshbooks.php',
	'includes/class-zic-freshbooks-oauth.php',
	'includes/class-zic-words.php',
	'includes/class-zic-mailer.php',
	'includes/class-zic-said.php',
	'includes/class-zic-links.php',
	'includes/class-zic-refunds.php',
	'includes/class-zic-exports.php',
	'includes/class-zic-payment-engine.php',
	'includes/class-zic-rest.php',
	'includes/class-zic-dashboard.php',
	'includes/class-zic-admin.php',
);
foreach ( $zic_includes as $rel ) {
	$path = ZIC_PLUGIN_DIR . $rel;
	try {
		if ( file_exists( $path ) ) {
			zdz_app_file( $path );
		}
	} catch ( \Throwable $e ) {
		zic_log( 'require failed: ' . $rel . ' :: ' . $e->getMessage() );
	}
}

/* ═══════════════════════════════════════════════════════════════════════════
 * ACTIVATION / DEACTIVATION (exposed to the bundle manifest)
 * ═══════════════════════════════════════════════════════════════════════════
 * The bundle's zorderz-apps.php calls these by name on plugin activation and on
 * a version bump. They create and update the tables; no row is written.
 */

/** Create/upgrade the schema. Idempotent (dbDelta) — safe to re-run. */
function zic_install_tables() {
	if ( class_exists( 'ZIC_DB' ) ) {
		ZIC_DB::install();
		ZIC_DB::payments_to_hundredths();
	}
	update_option( 'zic_db_version', ZIC_DB_VERSION, false );
}

function zic_activate() {
	zic_install_tables();
	if ( class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
		ZIC_FreshBooks_OAuth::schedule_cron();
	}
	// Route persistence (the /pay/<token> rewrite) is handled by the version-
	// guarded one-time flush on `init` below, NOT here: the bundle may call this
	// during plugins_loaded (before `init`), where a flush would regenerate the
	// rewrite set WITHOUT the theme's and other plugins' init-registered rules.
	delete_option( 'zic_rewrite_flushed' );
}

function zic_deactivate() {
	if ( class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
		ZIC_FreshBooks_OAuth::unschedule_cron();
	}
	// Re-flush on the next re-activation so the /pay route is re-persisted.
	delete_option( 'zic_rewrite_flushed' );
}

/**
 * Self-heal: create/upgrade the schema on load when the module is added to an
 * already-active bundle (no activation hook fires in that case). Cheap: a single
 * option read on the fast path. Mirrors the other bundled modules.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'zic_db_version' ) !== ZIC_DB_VERSION ) {
			zic_install_tables();
		}
	},
	5
);

if ( class_exists( 'ZIC_Words' ) ) {
	add_filter( 'zdz_identity_pack_consumers', array( 'ZIC_Words', 'register_pack' ) );
}

/* ── Its line on an invoice only says something: apps that read invoices pass over it ── */
if ( class_exists( 'ZIC_FreshBooks' ) ) {
	add_filter( 'zcc_quiet_words', array( 'ZIC_FreshBooks', 'quiet_words' ) );
}

/* ── Hosted pay route + shortcode ───────────────────────────────────── */
if ( class_exists( 'ZIC_REST' ) ) {
	add_filter( 'zdz_privacy_view_secret_links', array( 'ZIC_REST', 'secret_links' ) );
}
add_action(
	'init',
	zic_safe(
		function () {
			if ( class_exists( 'ZIC_REST' ) ) {
				ZIC_REST::add_rewrites();
			}
			if ( class_exists( 'ZIC_Dashboard' ) ) {
				ZIC_Dashboard::register_shortcode();
			}
		}
	)
);

// One-time, version-guarded flush AFTER all init rewrites are registered
// (priority 99), so the /pay/<token> rule is persisted on a fresh activation,
// an in-place bundle upgrade, or when this module is added to an already-active
// bundle — without ever wiping another component's rules by flushing too early.
add_action(
	'init',
	function () {
		if ( get_option( 'zic_rewrite_flushed' ) !== ZIC_VERSION ) {
			flush_rewrite_rules();
			update_option( 'zic_rewrite_flushed', ZIC_VERSION, false );
		}
	},
	99
);

add_action(
	'template_redirect',
	zic_safe(
		function () {
			if ( class_exists( 'ZIC_REST' ) ) {
				ZIC_REST::maybe_render_payment_page();
			}
		}
	),
	1   // before WordPress sends the browser on to the same address with a slash at its end, in an answer that caches keep
);

/* ── REST (namespaced under the theme's single ZDZ_REST_NS) ─────────── */
add_action(
	'rest_api_init',
	zic_safe(
		function () {
			if ( class_exists( 'ZIC_REST' ) ) {
				ZIC_REST::register_routes();
			}
		}
	)
);

/* ── Admin menus, settings, and admin-post handlers ─────────────────── */
add_action(
	'admin_menu',
	zic_safe(
		function () {
			if ( class_exists( 'ZIC_Admin' ) ) {
				ZIC_Admin::register_menus();
			}
		}
	)
);
add_action(
	'admin_init',
	zic_safe(
		function () {
			if ( class_exists( 'ZIC_Admin' ) ) {
				ZIC_Admin::register_settings();
			}
		}
	)
);

add_action( 'admin_post_zic_create_invoice', zic_safe( function () {
	if ( class_exists( 'ZIC_Admin' ) ) {
		ZIC_Admin::handle_create_invoice();
	}
} ) );
add_action( 'admin_post_zic_export_csv', zic_safe( function () {
	if ( class_exists( 'ZIC_Exports' ) ) {
		ZIC_Exports::handle_csv();
	}
} ) );
add_action( 'admin_post_zic_refund', zic_safe( function () {
	if ( class_exists( 'ZIC_Refunds' ) ) {
		ZIC_Refunds::handle_refund_post();
	}
} ) );
add_action( 'admin_post_zic_fb_oauth_start', zic_safe( function () {
	if ( class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
		ZIC_FreshBooks_OAuth::handle_start();
	}
} ) );
add_action( 'admin_post_zic_fb_oauth_callback', zic_safe( function () {
	if ( class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
		ZIC_FreshBooks_OAuth::handle_callback();
	}
} ) );

/* ── FreshBooks token refresh cron ──────────────────────────────────── */
add_action( 'zic_fb_token_refresh_cron', zic_safe( function () {
	if ( class_exists( 'ZIC_FreshBooks_OAuth' ) ) {
		ZIC_FreshBooks_OAuth::cron_refresh();
	}
} ) );

/* ── Payment-succeeded side effects (receipt + merchant notice) ─────── */
add_action(
	'zic_payment_succeeded',
	zic_safe(
		function ( $invoice_row, $payment_intent, $paid = null ) {
			if ( class_exists( 'ZIC_Mailer' ) ) {
				ZIC_Mailer::send_client_receipt( $invoice_row, $payment_intent, $paid );
				ZIC_Mailer::send_merchant_notification( $invoice_row, $payment_intent, $paid );
			}
		}
	),
	10,
	3
);
add_action(
	'zic_payment_check',
	zic_safe(
		function ( $invoice_row, $payment_intent, $paid = null ) {
			if ( class_exists( 'ZIC_Mailer' ) ) {
				ZIC_Mailer::send_check_notice( $invoice_row, $payment_intent, $paid );   // the office only: no receipt for an amount nobody asked
			}
		}
	),
	10,
	3
);
add_action(
	'zic_payment_repeated',
	zic_safe(
		function ( $invoice_row, $paid ) {
			if ( class_exists( 'ZIC_Mailer' ) ) {
				ZIC_Mailer::send_second_payment_notice( $invoice_row, $paid );
			}
		}
	),
	10,
	2
);

/* ═══════════════════════════════════════════════════════════════════════════
 * THEME INTEGRATION — DASHBOARD APP TILE
 * ═══════════════════════════════════════════════════════════════════════════
 * The theme's interfaces are not defined until after_setup_theme (WordPress
 * loads plugins before themes), so registration is deferred here. An admin-only
 * tool: the tile deep-links to the WP-Admin Invoices screen. Deps missing → the
 * app declines to register rather than failing.
 */
add_action(
	'after_setup_theme',
	function () {

		if ( ! interface_exists( '\\Zorderz\\Widget_App_Interface' ) ) {
			return;
		}

		$app = new class implements \Zorderz\Widget_App_Interface {

			public function get_config(): array {
				return array(
					'id'          => 'invoice',
					'nm'          => 'Invoices',
					'name'        => 'Invoices',
					'icon'        => 'file-text',
					'cat'         => 'Finance',
					'cc'          => '#0072B2',
					'desc'        => 'Create invoices and accept card payments.',
					'description' => 'Create invoices and accept card payments.',
					// Declarative intent only — live access is granted per user via
					// `zdz_allowed_apps` meta and resolved in ZDZ_Plugin_API. An
					// admin/office tool, so it is offered to the admin-tier roles
					// (verified against ZDZ_User_Roles), not the field/kiosk roles.
					'roles'       => array( 'administrator', 'zdz_owner', 'zdz_admin' ),
					'bridge_type' => 'inline_widget',
					'admin_url'   => admin_url( 'admin.php?page=zic_dashboard' ),
				);
			}

			public function render_mobile_view( int $user_id ): void {
				echo wp_kses_post( $this->tile_html() );
			}

			public function render_dashboard_widget( int $user_id ): ?string {
				return $this->tile_html();
			}

			/** Without a billing system, Estimates keeps the invoices made from its estimates itself: the way to them, for whoever may open them. */
			private function of_estimates(): string {
				if ( ! class_exists( 'ZEST_FreshBooks' ) || ZEST_FreshBooks::is_configured() || ! function_exists( 'zest_rest_admin_only' ) || ! zest_rest_admin_only() ) {
					return '';
				}
				return '<p>' . esc_html__( 'Invoices made from your estimates, and what was paid on them, are kept with the estimates.', 'zorderz' ) . '</p>'
					. '<a class="zic-widget-btn" href="' . esc_url( home_url( '/?zdz_docs=1' ) ) . '">' . esc_html__( 'Open estimates and invoices', 'zorderz' ) . '</a>';
			}

			/** A small panel that opens the admin Invoices screen. */
			private function tile_html(): string {
				$css = ZIC_PLUGIN_DIR . 'assets/css/widget.css';
				wp_enqueue_style( 'zic-widget-css', ZIC_PLUGIN_URL . 'assets/css/widget.css', array(), ZIC_VERSION . ( file_exists( $css ) ? '.' . filemtime( $css ) : '' ) );
				$own = $this->of_estimates();
				// No card payments set up, and the invoices of the estimates are kept here: those come first, and the other door says what it needs.
				$cards = '' === $own || ( class_exists( 'ZIC_Stripe' ) && '' !== (string) ZIC_Stripe::secret() );
				$url   = esc_url( admin_url( 'admin.php?page=' . ( $cards ? 'zic_dashboard' : 'zic_settings' ) ) );
				return '<div class="zic-widget">'
					. '<h3>' . esc_html__( 'Invoices', 'zorderz' ) . '</h3>'
					. ( $cards ? '' : $own )
					. '<p>' . ( $cards ? esc_html__( 'Create invoices and accept card payments.', 'zorderz' ) : esc_html__( 'To let a customer pay by card online, set up card payments first.', 'zorderz' ) ) . '</p>'
					. '<a class="zic-widget-btn" href="' . $url . '">' . ( $cards ? esc_html__( 'Open Invoices', 'zorderz' ) : esc_html__( 'Set up card payments', 'zorderz' ) ) . '</a>'
					. ( $cards ? $own : '' )
					. '</div>';
			}
		};

		add_filter(
			'zdz_register_apps',
			function ( $apps ) use ( $app ) {
				if ( is_array( $apps ) ) {
					$apps['invoice'] = $app;
				}
				return $apps;
			}
		);
	}
);
