<?php
/**
 * Module: Zorderz - Mailbox Identity
 * Description: One address book per account: the person's primary mailbox, the other addresses that
 *   reach it, and the business's shared mailboxes. The Inbox and the Scheduler use it, so
 *   mail to any address a person owns is known as theirs. No dashboard tile: a background resolver
 *   and an administrator's settings screen.
 * Version:     1.1.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin. It has no
 * dashboard tile and never registers with the `zdz_register_apps` filter: there is nothing here for
 * a person to open.
 *
 *   ZDZ_Mailbox_Identity  the resolver other apps call: address to account, account to addresses.
 *   ZMI_Store             a person's identity (user meta), the shared mailboxes and the settings.
 *   ZMI_Admin             the fields on a person's profile, the settings page, "Pull from Microsoft".
 *   ZMI_Graph_Fill        reads a mailbox's proxy addresses with the Scheduler's app-only token.
 *   ZMI_Import            loads many people from a pasted list: a preview, then only the lines that
 *                         match exactly one account.
 *
 * On every save the primary mailbox is also written to `zsch_mailbox`: the address the Scheduler's
 * settings page offers for this person, where an administrator confirms it. The addresses somebody
 * signs in with (`zdz_login_aliases`) are read here, as theirs, and never written.
 *
 * Nothing is set until an administrator does it here or in the list to import. It reads no mail; a shared
 * mailbox is only registered here, as an address that is the business's and never a person.
 *
 * @package Zorderz\Mailbox_Identity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZMI_DIR', plugin_dir_path( __FILE__ ) );

// Guarded, so that a copy of a class loaded from somewhere else (a must-use plugin, the theme) wins without a fatal error.
if ( ! class_exists( 'ZDZ_Mailbox_Identity' ) ) {
	zdz_app_file( ZMI_DIR . 'includes/class-zdz-mailbox-identity.php' );
}
if ( ! class_exists( 'ZMI_Store' ) ) {
	zdz_app_file( ZMI_DIR . 'includes/class-zmi-store.php' );
}
if ( ! class_exists( 'ZMI_Graph_Fill' ) ) {
	zdz_app_file( ZMI_DIR . 'includes/class-zmi-graph-fill.php' );
}
if ( ! class_exists( 'ZMI_Import' ) ) {
	zdz_app_file( ZMI_DIR . 'includes/class-zmi-import.php' );
}
if ( ! class_exists( 'ZMI_Admin' ) ) {
	zdz_app_file( ZMI_DIR . 'includes/class-zmi-admin.php' );
}

add_action( 'plugins_loaded', static function () {
	if ( is_admin() && class_exists( 'ZMI_Admin' ) ) {
		ZMI_Admin::register();
	}
} );

