<?php
/**
 * ZDP_App: Dot Plot on the home screen (the platform's Widget_App_Interface). The card is a shelf: the plots opened last,
 * and New plot. Opened, the same card is the app's page, with the form and the plots. Everything is drawn by
 * assets/js/widget.js from the app's own routes, which decide what each person sees.
 *
 * Required only from inside after_setup_theme, once the theme's interface is there.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ZDP_App' ) ) {

	class ZDP_App implements \Zorderz\Widget_App_Interface {

		public function get_config(): array {
			return array(
				'id'          => ZDP_APP_ID,
				'nm'          => __( 'Dot Plot', 'zorderz' ),
				'icon'        => 'chart-scatter',
				'cat'         => 'Admin',
				'cc'          => '#E69F00',
				'desc'        => __( 'Rows are people or jobs, columns are days, and a dot is something that happened.', 'zorderz' ),
				'roles'       => (array) apply_filters( 'zdz_dotplot_roles', array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_operator' ) ),
				'bridge_type' => 'inline_widget',
				'admin_url'   => '',
				// The classes that must be there once this app has loaded: with one missing (an upload
				// cut short), ZDZ_Plugin_API leaves the tile out and says so.
				'classes'     => array( 'ZDP_App', 'ZDP_Rest', 'ZDP_Ai', 'ZDP_Access', 'ZDP_Marks', 'ZDP_Rows', 'ZDP_Spec', 'ZDP_Grid', 'ZDP_Plots', 'ZDP_DB', 'ZDP_Lock' ),
			);
		}

		public function render_mobile_view( int $user_id ): void {
			echo (string) $this->render_dashboard_widget( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts below
		}

		/** null, not an empty card, for somebody the app is closed to. */
		public function render_dashboard_widget( int $user_id ): ?string {
			if ( '' !== ZDP_Access::why_not( $user_id ) ) {
				return null;
			}
			$kit = wp_style_is( 'zdz-kit-css', 'registered' ) ? array( 'zdz-kit-css' ) : array();
			wp_enqueue_style( 'zdp-widget', ZDP_URL . 'assets/css/widget.css', $kit, zdp_asset_ver( 'assets/css/widget.css' ) );
			wp_enqueue_script( 'zdp-widget', ZDP_URL . 'assets/js/widget.js', wp_script_is( 'zdz-kit-js', 'registered' ) ? array( 'zdz-kit-js' ) : array(), zdp_asset_ver( 'assets/js/widget.js' ), true );
			wp_localize_script(
				'zdp-widget',
				'zdpWidget',
				array(
					'rest'  => esc_url_raw( rest_url( ( defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1' ) . '/dotplot' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
					'app'   => ZDP_APP_ID,
					'words' => (object) ZDP_Script_Words::own(),
				)
			);
			return '<div class="zdp-w" id="zdp-widget" data-zdz-ask="off"><div class="zdp-view"><p class="zdp-quiet" role="status">' . esc_html__( 'Loading…', 'zorderz' ) . '</p></div>'
				. '<noscript>' . esc_html__( 'Dot Plot needs JavaScript.', 'zorderz' ) . '</noscript></div>';
		}
	}
}
