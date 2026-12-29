<?php
namespace Zorderz;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface App_Interface {

	/**
	 * Returns the app configuration for the frontend Springboard.
	 *
	 * Required keys:
	 *   'id'          => string
	 *   'nm'          => string
	 *   'icon'        => string
	 *   'cat'         => string
	 *   'cc'          => string
	 *   'desc'        => string
	 *   'roles'       => array
	 *   'bridge_type' => string ('iframe' | 'ajax_html' | 'redirect')
	 *   'admin_url'   => string
	 *
	 * @return array
	 */
	public function get_config(): array;

	/**
	 * Renders the mobile-optimized HTML for the frontend SPA.
	 *
	 * @param int $user_id The current WordPress user ID
	 * @return void
	 */
	public function render_mobile_view( int $user_id ): void;
}

/**
 * An app with an inline dashboard widget: its widget is drawn on the dashboard
 * itself. An app that implements only App_Interface is a tile that opens by its
 * bridge_type (iframe, ajax_html or redirect).
 */
interface Widget_App_Interface extends App_Interface {

	/**
	 * Renders the HTML skeleton for the inline dashboard widget.
	 *
	 * Return lightweight HTML (buttons, containers). Heavy data should
	 * be loaded asynchronously via AJAX after the page renders.
	 *
	 * @param int $user_id The current WordPress user ID.
	 * @return string|null Widget HTML, or null if nothing to display.
	 */
	public function render_dashboard_widget( int $user_id ): ?string;
}