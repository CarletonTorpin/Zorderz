<?php
/**
 * What deleting this plugin takes with it: the figures kept beside the answers of accounts whose chat is totals only
 * (options zana_agg_figs_<chat id>, ZANA_Agg_Lane::FIGS_OPT). Without the plugin they mean nothing.
 *
 * Nothing else. Chats, settings and every app's own tables stay, so a business that puts the plugin back finds its work.
 * An update (Plugins, Add Plugin, "Replace current with uploaded") does not run this file.
 *
 * @package Zorderz
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

( function () {
	global $wpdb;
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'zana_agg_figs_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- once, as the plugin is deleted
	foreach ( (array) $names as $name ) {
		if ( 1 === preg_match( '/\Azana_agg_figs_[1-9][0-9]{0,18}\z/', (string) $name ) ) {
			delete_option( (string) $name );
		}
	}
} )();
