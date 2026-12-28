<?php
/**
 * Plugin Name: Zorderz Messaging
 * Plugin URI:  https://zorderz.org
 * Description: One-to-one direct messages and team channels inside Zorderz. @mentions, phone notifications held to quiet hours, estimate and invoice cards shared one document at a time.
 * Version:     1.12.1
 * Author:      Zorderz
 * Text Domain: zdz-internal-messaging
 * Requires PHP: 8.0
 *
 * Team messaging that lives inside the app: one-to-one direct messages and channels (Core's #announcements, plus
 * whatever the business creates or its Identity Pack lists), @mentions, phone notifications, and estimate and
 * invoice cards.
 *
 * WHO. Everyone with Messages reads and writes. The shared device (`zdz_general`) reads #announcements and does
 * nothing else: zim_user_can_write() is asked on every write path, in AJAX, REST, and the model itself. An account in
 * Privacy View messages only the administrator chosen for it (ZIM_Privacy_View). While the chat's customer-facing mode
 * is on for a person, nothing of this app is drawn and every endpoint answers 404.
 *
 * REAL TIME is HTTP polling: at most two requests at a time per tab (the open conversation and the list), every ten
 * seconds (filter `zim_poll_interval_ms`), slower while the host fails, and none while the tab is hidden.
 *
 * NOTICES. A push for a mention and for the first unread message of a conversation (ZIM_Push), held to the person's
 * quiet hours (ZDZ_Quiet_Hours); several released together become one (ZIM_Notifications). A direct message also goes
 * as an email, at most once per conversation every 30 minutes (filter `zim_email_cooldown_seconds`; 0: every time),
 * and replying to that email posts back into the conversation (ZIM_Email_Reply; the Knowledge Vault's mailbox reader
 * hands such replies over, so the mailbox has one reader).
 *
 * DOCUMENTS. "#1234" opens the estimate and "invoice #1234" the invoice, inside the app and read only, for whoever may
 * see it or was shared that one document (ZIM_Doc_Shares). Vault documents (ZIM_Vault_Cards) and shared photos and
 * videos (ZIM_Media_Cards) show as cards. A video with chapters pasted from a web page plays in the message,
 * with its chapters (ZIM_Messages::extract_video_embeds()).
 *
 * OTHER APPS use the filters `zim_dm_send` (ZIM_DM_Send), `zim_postable_channels` and `zim_channel_post`
 * (ZIM_Channel_Post), and `zim_queue_notice` (ZIM_Notices), the action `zim_message_posted`, the read verbs messaging.push_setup and messaging.unread_counts, and the routes under zim/v1
 * (ZIM_REST). No outside service is called directly.
 *
 * The limits below (size of a file, time to edit, ...) are constants a site may define for itself first, in wp-config.php.
 * "Design rule N" in this app's comments is a row of the table in README.md.
 *
 * TABLES (db/migrate-1.0.0.php):
 *  wp_zim_conversations       channels and direct conversations
 *  wp_zim_members             who is in which conversation, and how far they have read
 *  wp_zim_messages            the messages (FULLTEXT on body)
 *  wp_zim_attachments         the files of a message
 *  wp_zim_mentions            who was mentioned (kept when a message is deleted)
 *  wp_zim_push_subscriptions  the devices a person gets notifications on, per sign-in
 *  wp_zim_notification_queue  notices waiting for the end of somebody's quiet hours, and those sent
 *  wp_zim_doc_grants          one document shared with the people of one conversation
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZIM_VERSION', '1.12.1' );
define( 'ZIM_PLUGIN_FILE', __FILE__ );
define( 'ZIM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZIM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ZIM_NONCE', 'zim_nonce' );

// Attachment policy (design rule 9).
if ( ! defined( 'ZIM_MAX_UPLOAD_BYTES' ) ) {
	define( 'ZIM_MAX_UPLOAD_BYTES', 5 * 1024 * 1024 ); // 5 MB
}
if ( ! defined( 'ZIM_ATTACHMENT_RETENTION_DAYS' ) ) {
	define( 'ZIM_ATTACHMENT_RETENTION_DAYS', 30 );
}

if ( ! defined( 'ZIM_ALLOWED_MIMES' ) ) {
	define( 'ZIM_ALLOWED_MIMES', wp_json_encode( array(
		'jpg|jpeg' => 'image/jpeg',
		'png'      => 'image/png',
		'webp'     => 'image/webp',
		'gif'      => 'image/gif',
		'heic'     => 'image/heic',
		'pdf'      => 'application/pdf',
	) ) );
}

// Message edit window (design rule 3).
if ( ! defined( 'ZIM_EDIT_WINDOW_SECONDS' ) ) {
	define( 'ZIM_EDIT_WINDOW_SECONDS', 5 * MINUTE_IN_SECONDS );
}

// Push subscription rotation (design rule 6).
if ( ! defined( 'ZIM_PUSH_ROTATION_DAYS' ) ) {
	define( 'ZIM_PUSH_ROTATION_DAYS', 90 );
}

// Email fallback cooldown.
if ( ! defined( 'ZIM_EMAIL_DIGEST_COOLDOWN_SECONDS' ) ) {
	define( 'ZIM_EMAIL_DIGEST_COOLDOWN_SECONDS', 30 * MINUTE_IN_SECONDS );
}

// Quiet hours when nobody has set any (ZDZ_Quiet_Hours asks the person's own first, then the business's).
define( 'ZIM_DEFAULT_QUIET_START', '21:00' );
define( 'ZIM_DEFAULT_QUIET_END',   '07:00' );

/**
 * Helper — return the allowed-MIME whitelist as a PHP array every call site
 * can hand straight to wp_handle_upload( …, [ 'mimes' => … ] ).
 */
function zim_allowed_mimes() {
	return json_decode( ZIM_ALLOWED_MIMES, true );
}

/**
 * Roles that get *read-only* access to messaging.
 *
 * The shared device's account (`zdz_general`) reads #announcements and never
 * sends, posts, edits, deletes, uploads, or opens a conversation. Every surface
 * asks this one list. Filterable, so another read-only role needs no code.
 *
 * @return string[] lowercase role slugs
 */
function zim_read_only_roles() {
	return (array) apply_filters( 'zim_read_only_roles', array( 'zdz_general' ) );
}

/**
 * Is this user one of the messaging read-only roles (the shared device's)?
 *
 * Read-only users can load the widget and read conversations they belong to
 * (in practice: #announcements, which auto-joins everyone), but every write
 * path refuses them — deterministically, server-side. See zim_user_can_write().
 *
 * @param int|null $user_id  Defaults to current user when null/0.
 * @return bool
 */
function zim_user_is_read_only( $user_id = null ) {
	$user_id = ( $user_id && (int) $user_id > 0 ) ? (int) $user_id : get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}
	if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $user_id ) ) {
		return true;   // the shared device, by the platform's trait, whichever role carries it (no filter lifts this)
	}
	$u = get_userdata( $user_id );
	if ( ! $u ) {
		return false;
	}
	$ro = array_map( 'strtolower', zim_read_only_roles() );
	foreach ( (array) $u->roles as $role ) {
		if ( in_array( strtolower( (string) $role ), $ro, true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * May this user perform write actions (post/send/DM/edit/delete/upload/create)?
 *
 * Inverse of zim_user_is_read_only(). Every mutation entry point — AJAX
 * handlers, the REST /post route, and the model-layer ZIM_Messages::post()
 * and ZIM_DMs::get_or_create_conversation() — consults this so that no single
 * forgotten check can re-open a write path for the shared account.
 *
 * @param int|null $user_id  Defaults to current user when null/0.
 * @return bool
 */
function zim_user_can_write( $user_id = null ) {
	return ! zim_user_is_read_only( $user_id );
}

/**
 * Does the given user have access to the messaging plugin?
 *
 * Dual capability check:
 *   WordPress admin (manage_options) OR Zorderz custom (zdz_access_app).
 *
 * Use this everywhere instead of raw `current_user_can('zdz_access_app')` so
 * admins who haven't been explicitly granted the custom cap still get access.
 *
 * Read-only roles (the shared device's `zdz_general`) are let in here
 * too: that role has only `read` and NOT `zdz_access_app`, yet it must read
 * #announcements. Every write path is refused separately
 * (zim_user_can_write()), and seed_defaults() can join it to #announcements.
 *
 * @param int|null $user_id  Defaults to current user when null/0.
 * @return bool
 */
function zim_user_has_access( $user_id = null ) {
	if ( zim_user_is_read_only( $user_id ) ) {
		return true;
	}
	if ( $user_id && (int) $user_id > 0 ) {
		return user_can( (int) $user_id, 'manage_options' )
		    || user_can( (int) $user_id, 'zdz_access_app' );
	}
	return current_user_can( 'manage_options' )
	    || current_user_can( 'zdz_access_app' );
}

// ── Activation ─────────────────────────────────────────────────────
register_activation_hook( __FILE__, 'zim_activate' );

function zim_activate() {
	require_once ZIM_PLUGIN_DIR . 'db/migrate-1.0.0.php';
	ZIM_Migrate_1_0_0::run();

	// Seed default channels + auto-join existing users by role.
	zdz_app_file( ZIM_PLUGIN_DIR . 'includes/class-zim-channels.php' );
	ZIM_Channels::seed_defaults();

	// Make the tile visible to every eligible user on first install.
	// The theme shows a tile only when the per-user `zdz_allowed_apps` meta
	// lists it, except to administrator-class roles (zdz_owner, zdz_admin,
	// manage_options), which need no grant.
	zim_grant_tile_to_all_eligible_users();

	// Schedule crons.
	if ( ! wp_next_scheduled( 'zim_cron_dispatch_notifications' ) ) {
		wp_schedule_event( time() + 60, 'zim_every_minute', 'zim_cron_dispatch_notifications' );
	}
	if ( ! wp_next_scheduled( 'zim_cron_purge_attachments' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'zim_cron_purge_attachments' );
	}
	if ( ! wp_next_scheduled( 'zim_cron_rotate_push_keys' ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'zim_cron_rotate_push_keys' );
	}

	update_option( 'zim_db_version', ZIM_VERSION );
}

/**
 * Grant the `internal-messaging` app to every user with `zdz_access_app`
 * (unless they've been explicitly denied it). Idempotent — safe to call
 * repeatedly. Invoked on activation and on login.
 *
 * Design decision: we do NOT touch users whose role already grants
 * admin-class app visibility (zdz_owner / zdz_admin / manage_options) because
 * the theme's plugin-api shortcircuits them past the allowed_apps check.
 * Adding to their meta is wasted metadata.
 */
function zim_grant_tile_to_all_eligible_users() {
	$users = get_users( array(
		'fields'   => array( 'ID', 'roles' ),
		'capability' => 'zdz_access_app', // honoured on WP 5.9+
		'number'   => -1,
	) );
	foreach ( $users as $u ) {
		zim_grant_tile_to_user( (int) $u->ID );
	}
}

/**
 * Grant to one user. Hooked on wp_login so users created/promoted after
 * messaging was activated also get the tile without a manual re-run.
 */
function zim_grant_tile_to_user( $user_id ) {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) return;
	if ( ! zim_user_has_access( $user_id ) ) return;

	$denied = get_user_meta( $user_id, 'zdz_denied_apps', true );
	if ( is_array( $denied ) && in_array( 'internal-messaging', $denied, true ) ) {
		// Admin has explicitly denied messaging for this user — respect that.
		return;
	}
	$allowed = get_user_meta( $user_id, 'zdz_allowed_apps', true );
	if ( ! is_array( $allowed ) ) $allowed = array();
	if ( ! in_array( 'internal-messaging', $allowed, true ) ) {
		$allowed[] = 'internal-messaging';
		update_user_meta( $user_id, 'zdz_allowed_apps', $allowed );
	}
}

// On login, top up the grant for any user who doesn't yet have it.
add_action( 'zdz_person_apps_set', 'zim_grant_tile_to_user' ); // a new account, or a new role
add_action( 'wp_login', function( $user_login, $user ) {
	if ( $user instanceof WP_User ) {
		zim_grant_tile_to_user( $user->ID );
	}
}, 10, 2 );

// Custom minute cadence for the notification dispatcher.
add_filter( 'cron_schedules', function( $schedules ) {
	if ( empty( $schedules['zim_every_minute'] ) ) {
		$schedules['zim_every_minute'] = array(
			'interval' => 60,
			// A plain string, NOT __(): the cron_schedules filter runs before `init`, where a translation call raises
			// a PHP notice on every request, and a notice printed into an AJAX answer breaks its JSON. Only
			// administrators see the label.
			'display'  => 'Every minute (Messaging)',
		);
	}
	return $schedules;
} );

// ── Media Library exclusion ─────────────────────────────────────────
// Messaging chat attachments are stored as private WP attachment posts with
// meta key `_zim_chat_attachment`. We exclude them from the admin Media
// Library so they don't clutter the shared media grid. Users can still
// view their images through the chat thread where they were shared.
add_action( 'pre_get_posts', function ( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() ) return;
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'upload' !== $screen->id ) return;
	$meta_query = $query->get( 'meta_query' ) ?: array();
	$meta_query[] = array(
		'key'     => '_zim_chat_attachment',
		'compare' => 'NOT EXISTS',
	);
	$query->set( 'meta_query', $meta_query );
} );
// Also filter AJAX media queries (used by the Media Library modal/grid).
add_filter( 'ajax_query_attachments_args', function ( $args ) {
	$args['meta_query'] = $args['meta_query'] ?? array();
	$args['meta_query'][] = array(
		'key'     => '_zim_chat_attachment',
		'compare' => 'NOT EXISTS',
	);
	return $args;
} );

// ── Deactivation ───────────────────────────────────────────────────
register_deactivation_hook( __FILE__, 'zim_deactivate' );

function zim_deactivate() {
	// "Deactivating preserves data". Do NOT drop tables.
	wp_clear_scheduled_hook( 'zim_cron_dispatch_notifications' );
	wp_clear_scheduled_hook( 'zim_cron_purge_attachments' );
	wp_clear_scheduled_hook( 'zim_cron_rotate_push_keys' );
	// The email↔DM bridge's own mailbox check.
	wp_clear_scheduled_hook( 'zim_email_reply_self_poll' );
}

// ── DB upgrade on version bump ────────────────────────────────────
add_action( 'plugins_loaded', 'zim_maybe_upgrade', 5 );

function zim_maybe_upgrade() {
	$db_ver = get_option( 'zim_db_version', '0' );
	if ( version_compare( $db_ver, ZIM_VERSION, '<' ) ) {
		require_once ZIM_PLUGIN_DIR . 'db/migrate-1.0.0.php';
		ZIM_Migrate_1_0_0::run();
		update_option( 'zim_db_version', ZIM_VERSION );
		// Flag so the includes-loader re-seeds after classes are available.
		update_option( 'zim_needs_reseed', '1' );
	}
}

// ── Load all class files ───────────────────────────────────────────
add_action( 'plugins_loaded', 'zim_load_includes' );

function zim_load_includes() {
	$dir = ZIM_PLUGIN_DIR . 'includes/';
	foreach ( glob( $dir . '*.php' ) as $file ) {
		zdz_app_file( $file );
	}

	// Wire cron callbacks after classes are loaded.
	add_action( 'zim_cron_dispatch_notifications', array( 'ZIM_Notifications', 'dispatch_due' ) );
	if ( class_exists( 'ZIM_Notices' ) ) {
		ZIM_Notices::init();   // zim_queue_notice: another app's notice, held to quiet hours (the theme's alert router)
	}
	if ( class_exists( 'ZIM_DM_Send' ) ) {
		ZIM_DM_Send::init();   // zim_dm_send: Messages' own seam for a direct message pressed in another app (the chat)
	}
	if ( class_exists( 'ZIM_Channel_Post' ) ) {
		ZIM_Channel_Post::init();   // zim_postable_channels and zim_channel_post: the same for a post in a team channel
	}
	add_action( 'zim_cron_purge_attachments',      array( 'ZIM_Attachments', 'cron_purge' ) );
	add_action( 'zim_cron_purge_attachments',      array( 'ZIM_Doc_Shares', 'purge_old' ) );
	add_action( 'zim_cron_rotate_push_keys',       array( 'ZIM_Push', 'rotate_keys_if_due' ) );

	// A chat file is served ONLY through this login + member + token gate; the browser
	// never receives the file's own address. See ZIM_Attachments::maybe_serve().
	add_action( 'template_redirect', array( 'ZIM_Attachments', 'maybe_serve' ) );
	add_filter( 'zdz_file_door_closed', array( 'ZIM_Attachments', 'only_by_its_own_link' ), 10, 2 );

	// The two-way email ↔ DM bridge. Registers the guarded self-poll
	// fallback (a no-op whenever the Knowledge Vault mailbox is active — the
	// vault is the primary reader and hands DM replies to us). Outbound minting
	// and inbound handling are static and need no wiring here.
	if ( class_exists( 'ZIM_Email_Reply' ) ) {
		ZIM_Email_Reply::boot();
	}

	// Boot the AJAX router + admin page.
	if ( class_exists( 'ZIM_Dashboard' ) ) {
		new ZIM_Dashboard();
	}
	if ( is_admin() && class_exists( 'ZIM_Admin' ) ) {
		new ZIM_Admin();
	}

	// Deferred re-seed: runs after classes are loaded when a version bump
	// flagged the need. Both seed_defaults and tile-grant are idempotent.
	if ( get_option( 'zim_needs_reseed' ) === '1' ) {
		delete_option( 'zim_needs_reseed' );
		if ( class_exists( 'ZIM_Channels' ) ) {
			ZIM_Channels::seed_defaults();
		}
		zim_grant_tile_to_all_eligible_users();
	}

	// Invalidate Web Push subscriptions on logout (design rule 6): only the device signing out (its session's rows).
	add_action( 'clear_auth_cookie', array( 'ZIM_Push', 'on_logout' ) );
	// messaging.push_setup, the read verb Settings -> Notifications asks (ZDZ_Push_Setup).
	add_filter( 'zdz_register_capabilities', array( 'ZIM_Push', 'register_capabilities' ) );
	// messaging.unread_counts: this person's unread messages as Messages' own badge counts them (counts only).
	add_filter( 'zdz_register_capabilities', array( 'ZIM_Unread_Counts', 'register_capabilities' ) );
	// Someone added after the installation joins the channels of their role (#announcements for everyone).
	add_action( 'zdz_person_apps_set', array( 'ZIM_Channels', 'join_seeded' ), 20 );
	// The business's own channels, from its Identity Pack (org.yml messaging.channels).
	add_filter( 'zdz_identity_pack_consumers', array( 'ZIM_Channels', 'pack_consumer' ) );
	// The class names the business's own pages use around a video and its chapters, and the video sites that play in a
	// message (mappings.yml messaging.video_embed_classes, messaging.video_hosts).
	add_filter( 'zdz_identity_pack_consumers', array( 'ZIM_Messages', 'pack_consumer' ) );

	// Full-page route — ?zim_page=1 renders the inline widget full-viewport.
	add_action( 'template_redirect', 'zim_maybe_render_full_page' );

	// Team bottom-nav tab injector.
	// Enqueues only on the theme's front page (is_front_page), where the
	// .bnav bottom nav lives. Skipped on admin, on the messaging full-page
	// route itself (would cause recursion), and for logged-out users.
	add_action( 'wp_enqueue_scripts', 'zim_enqueue_nav_inject' );
}

function zim_enqueue_nav_inject() {
	if ( is_admin() ) return;
	if ( ! is_user_logged_in() ) return;
	if ( ! empty( $_GET['zim_page'] ) ) return; // don't inject into ourselves
	// Asked for on every front-end page: whether a page is the app shell cannot be told reliably here
	// (is_front_page() is false on some set-ups), so the script itself looks for #view-main and .bnav and
	// does nothing without them.
	if ( ! function_exists( 'zim_user_has_access' ) || ! zim_user_has_access() ) return;
	// Somebody whose Messages is turned off (User Management, Permissions) has no Team button either, an administrator too.
	if ( in_array( 'internal-messaging', (array) get_user_meta( get_current_user_id(), 'zdz_denied_apps', true ), true ) ) return;

	wp_enqueue_style(
		'zim-nav-inject',
		ZIM_PLUGIN_URL . 'assets/css/nav-inject.css',
		array(),
		ZIM_VERSION
	);
	wp_enqueue_script(
		'zim-nav-inject',
		ZIM_PLUGIN_URL . 'assets/js/nav-inject.js',
		array(),
		ZIM_VERSION,
		true
	);
	wp_localize_script( 'zim-nav-inject', 'zimNavData', array(
		'ajaxUrl' => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( ZIM_NONCE ),
		'home'    => home_url( '/' ),
		'label'   => __( 'Team', 'zorderz' ),   // the bottom bar's word, in the site's language
	) );
}

/**
 * Register REST routes (cross-plugin coordination surfaces).
 * Runs only on REST requests — zero cost on other page loads.
 */
add_action( 'rest_api_init', function () {
	if ( class_exists( 'ZIM_REST' ) ) {
		ZIM_REST::register_routes();
	}
} );

/**
 * Full-page view handler for the phone view and direct links.
 *
 * Pattern: /?zim_page=1 — theme bridge opens this in its iframe/app shell.
 * Applies the same customer-facing hide as the inline widget (design rule 5).
 */
function zim_maybe_render_full_page() {
	if ( empty( $_GET['zim_page'] ) ) {
		return;
	}
	if ( ! is_user_logged_in() || ! zim_user_has_access() ) {
		zim_render_unavailable();
		exit;
	}

	// Hard-block under customer-facing mode. Never leak existence.
	if ( ! ZIM_Widget::should_render() ) {
		zim_render_unavailable();
		exit;
	}

	// Delegate to the widget renderer, but in full-page chrome.
	$widget = new ZIM_Widget();
	status_header( 200 );
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );

	$html = $widget->render_dashboard_widget( get_current_user_id(), 'fullpage' );
	if ( null === $html ) {
		zim_render_unavailable();
		exit;
	}

	$is_embed = ! empty( $_GET['zdz_embed'] );

	// Respect user's theme preference even in embed mode.
	// The theme stores preference in localStorage.zdz_theme (client-side only),
	// so we can't read it from PHP. Instead we render a tiny inline script
	// that reads localStorage on iframe boot and sets data-theme before the
	// stylesheet paints, avoiding a flash of wrong colors.
	$initial_theme = 'system'; // default fallback

	echo '<!doctype html><html data-theme="' . esc_attr( $initial_theme ) . '"><head><meta charset="utf-8">';
	echo '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">';
	echo '<title>Messaging</title>';
	// Inline theme-sync script — runs before any CSS paint, no FOUC.
	echo '<script>(function(){try{var t=localStorage.getItem("zdz_theme");if(t){document.documentElement.setAttribute("data-theme",t);}}catch(e){}})();</script>';
	if ( $is_embed ) {
		// Embed mode: skip theme admin bar/footer. Include theme token CSS
		// for dark mode, but NOT app.css (which sets body{visibility:hidden}
		// pending a zdz-ready class our code never adds).
		echo '<style>';
		echo "html,body{margin:0;padding:0;height:100%;overflow:hidden;background:var(--sys-bg,transparent);";
		echo "font-family:'Inter',system-ui,-apple-system,sans-serif;";
		echo "-webkit-font-smoothing:antialiased;color:var(--sys-text,#e2e8f0);}";
		echo '.zim-fullpage .zim-w{height:100vh;max-height:100vh;border:0;border-radius:0;}';
		echo '</style>';
		$theme_css_url = get_stylesheet_uri();
		if ( $theme_css_url ) {
			// Versioned like the theme's own enqueue: an unversioned, cached style.css could leave the type roles
			// (--zdz-type-*) undefined in this frame.
			echo '<link rel="stylesheet" href="' . esc_url( add_query_arg( 'ver', zim_theme_css_ver(), $theme_css_url ) ) . '">';
		}
		// The app's own Inter (the theme's self-hosted faces) when the theme ships them; the system font otherwise.
		if ( function_exists( 'get_template_directory' ) && is_readable( get_template_directory() . '/assets/css/fonts.css' ) ) {
			echo '<link rel="stylesheet" href="' . esc_url( add_query_arg( 'ver', zim_theme_css_ver(), get_template_directory_uri() . '/assets/css/fonts.css' ) ) . '">';
		}
		wp_print_styles( array( 'zim-widget-css' ) );
		wp_print_scripts( array( 'marked-js', 'dompurify', 'zim-widget-js' ) );
	} else {
		// Standalone full-page: include theme assets so tokens resolve.
		wp_head();
	}
	echo '</head><body class="zim-fullpage' . ( $is_embed ? ' zim-embed' : '' ) . ( zim_is_compact() ? ' zim-compact' : '' ) . '">';
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	if ( ! $is_embed ) {
		wp_footer();
	}
	echo '</body></html>';
	exit;
}

/**
 * The theme stylesheet's cache key: the theme's version (ZDZ_THEME_VERSION / ZDZ_THEME_VER_FLOOR / wp_get_theme) and
 * the file's own time, as the theme's own asset version does.
 */
function zim_theme_css_ver() {
	$v = defined( 'ZDZ_THEME_VERSION' ) ? (string) ZDZ_THEME_VERSION : ( defined( 'ZDZ_THEME_VER_FLOOR' ) ? (string) ZDZ_THEME_VER_FLOOR : (string) wp_get_theme()->get( 'Version' ) );
	$f = function_exists( 'get_stylesheet_directory' ) ? get_stylesheet_directory() . '/style.css' : '';
	$t = ( $f && is_readable( $f ) ) ? (string) filemtime( $f ) : '';
	$k = trim( $v . '.' . $t, '.' );
	return '' !== $k ? $k : ZIM_VERSION;
}

/**
 * The one-thread compact view the chat docks under its answer: /?zim_page=1&zdz_embed=dock&zim_compact=1&c=<id>.
 * Messages draws its own thread (no data crosses apps; membership is checked by the same fetch as always): no
 * sidebar, no header, the last messages and the composer.
 */
function zim_is_compact() {
	return isset( $_GET['zim_compact'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['zim_compact'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display switch for the page; it changes nothing.
}

/**
 * Render the theme's "not available" fallback template. Identical to the
 * dashboard's empty-apps state — reveals NOTHING about this plugin's
 * existence. Used for customer-facing hide and for unauthenticated access.
 */
function zim_render_unavailable() {
	status_header( 200 ); // NOT 403 — 403 leaks existence (design rule 5).
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html><head><meta charset="utf-8"><title>Not available</title>';
	echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
	echo '<style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;color:#64748b;background:#f8fafc}p{max-width:28ch;text-align:center}</style>';
	echo '</head><body><p>This feature isn\'t available right now.</p></body></html>';
}

/**
 * ────────────────────────────────────────────────────────
 * THE TILE. Inside after_setup_theme: the theme's interfaces do not exist before it.
 */
add_action( 'after_setup_theme', function() {

	// Ensure widget class is available for registration.
	if ( ! class_exists( 'ZIM_Widget' ) ) {
		// Classes are normally loaded by zim_load_includes() on plugins_loaded(5),
		// but after_setup_theme fires after plugins_loaded, so they are already in.
		return;
	}

	if ( interface_exists( '\Zorderz\Widget_App_Interface' ) ) {

		class ZIM_App implements \Zorderz\Widget_App_Interface {

			public function get_config(): array {
				return array(
					'id'          => 'internal-messaging',
					'nm'          => 'Messages',
					'icon'        => 'message-square',
					'cat'         => 'Team',
					'cc'          => '#56B4E9',
					'desc'        => 'Team messaging, channels, @mentions.',
					// zdz_general (the shared device) sees the tile and reads #announcements;
					// every write path refuses it (zim_user_can_write()).
					'roles'       => array( 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech', 'zdz_general' ),
					'bridge_type' => 'inline_widget',
					'admin_url'   => home_url( '/?zim_page=1' ),
				);
			}

			public function render_mobile_view( int $user_id ): void {
				// The inline widget is what people see; this is for a shell that routes to the mobile view directly.
				echo '<iframe src="' . esc_url( home_url( '/?zim_page=1&zdz_mobile=1' ) ) . '" style="width:100%;height:100%;border:none;" title="Messages"></iframe>';
			}

			public function render_dashboard_widget( int $user_id ): ?string {
				// Customer-facing hard-block (design rule 5).
				if ( ! ZIM_Widget::should_render() ) {
					return null;
				}
				$widget = new ZIM_Widget();
				return $widget->render_dashboard_widget( $user_id, 'inline' );
			}
		}

		add_filter( 'zdz_register_apps', function( $apps ) {
			$apps['internal-messaging'] = new ZIM_App();
			return $apps;
		} );
	}
} );


/*
 * This app's main actions, counted in the theme's Usage view (wp-admin -> User Management -> Usage, "What people do
 * inside the apps"). Each is recorded on the server where the action succeeded, never on a click that failed, through
 * ZDZ_Usage::record(), which applies the usage-records consent (ZDZ_Consent::may_record), keeps no IP and stores the
 * item's number only, never a name or a message.
 */
add_filter( 'zdz_register_usage_actions', function ( $a ) {
	$a['internal-messaging'] = array(
		'message_sent'    => 'Sent a message',
		'message_edited'  => 'Edited a message',
		'document_shared' => 'Shared an estimate or invoice',
		'channel_created' => 'Created a channel',
	);
	return $a;
} );
if ( ! function_exists( 'zim_usage' ) ) {
	/** Record one of this app's actions; $ref a number (the item's id) or 0. Nothing at all without the usage service. */
	function zim_usage( $key, $ref = 0, $opts = array() ) {
		if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) ) {
			ZDZ_Usage::record( 'internal-messaging', (string) $key, $ref, (array) $opts );
		}
	}
}
