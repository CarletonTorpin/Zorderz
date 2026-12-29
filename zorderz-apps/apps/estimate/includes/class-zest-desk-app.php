<?php
/**
 * ZEST_Desk_App - the Document desk's tile (inline widget). Loaded only while the desk is on and the theme has the app
 * interface (ZEST_Desk::register_app()).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Desk_App implements \Zorderz\Widget_App_Interface {

	public function get_config(): array {
		return array(
			'id'          => ZEST_Desk::APP_ID,
			'nm'          => __( 'Document desk', 'zorderz' ),
			'icon'        => 'file-plus',
			'cat'         => 'Sales',
			'cc'          => self::colour(),
			'desc'        => __( 'Make, send and track estimates and invoices, and record payments.', 'zorderz' ),
			'roles'       => ZEST_Desk::roles(),
			'bridge_type' => 'inline_widget',
			'admin_url'   => '',
		);
	}

	/** The Estimates tile's own colour: the desk is its sibling. */
	private static function colour(): string {
		return class_exists( 'ZEST_App' ) ? (string) ( ( new ZEST_App() )->get_config()['cc'] ?? '' ) : '';
	}

	public function render_mobile_view( int $user_id ): void {
		echo ZEST_Desk::render( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in ZEST_Desk::render()
	}

	/** Nothing at all for the shared device or an account in Privacy View. */
	public function render_dashboard_widget( int $user_id ): ?string {
		return ZEST_Desk::may_use( $user_id ) ? ZEST_Desk::render( $user_id ) : null;
	}
}
