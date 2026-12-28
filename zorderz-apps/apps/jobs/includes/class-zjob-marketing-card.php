<?php
/**
 * ZJOB_Marketing_Card — the small Marketing card on the home screen (app id `marketing`): a button for each log this
 * person may start, and one line that says what is out now, which opens the Marketing side of Projects.
 *
 * Whose card it is, and its buttons, is ZJOB_Marketing_Rules'. The card writes nothing: a button opens the app that
 * owns the step with options that app already takes, and the line is the Marketing side's own list, asked once for what
 * is out now when the card is drawn (marketing-card.js).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Marketing_Card implements \Zorderz\Widget_App_Interface {

	const APP_ID = ZJOB_Marketing_Rules::APP_ID;

	public function get_config(): array {
		return array(
			'id'          => self::APP_ID,
			'nm'          => __( 'Marketing', 'zorderz' ),
			'icon'        => 'megaphone',
			'cat'         => 'Field',
			'cc'          => '#009E73',
			'desc'        => __( 'Log a trailer or yard signs, start door hangers, and see what is out now.', 'zorderz' ),
			'roles'       => array(), // whoever the card is for holds it (ZJOB_Marketing_Rules::grant())
			'bridge_type' => 'inline_widget',
			'admin_url'   => '',
		);
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		$acts = ZJOB_Marketing_Rules::card_for( $user_id );
		if ( null === $acts ) {
			return null;
		}
		wp_enqueue_style( 'zjob-projects', ZJOB_URL . 'assets/css/projects.css', array(), zjob_asset_ver( 'assets/css/projects.css' ) );
		wp_enqueue_script( 'zjob-marketing-card', ZJOB_URL . 'assets/js/marketing-card.js', array(), zjob_asset_ver( 'assets/js/marketing-card.js' ), true );
		wp_localize_script( 'zjob-marketing-card', 'zjobMarketingCard', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( ZJOB_NONCE ),
			'line'    => ZJOB_Marketing::may_see( $user_id ),
			'words'   => ZJOB_Marketing::words(),
		) );
		return self::markup( $acts );
	}

	public function render_mobile_view( int $user_id ): void {
		$html = $this->render_dashboard_widget( $user_id );
		echo null === $html ? '<div class="zprj-empty">' . esc_html__( 'Marketing is not open to this account.', 'zorderz' ) . '</div>' : $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in markup()
	}

	/** The card's HTML, from checked buttons. */
	public static function markup( array $acts ): string {
		$html = '';
		foreach ( $acts as $a ) {
			$html .= '<button type="button" class="zprj-btn" data-mc-app="' . esc_attr( $a['app'] ) . '" data-mc-options="' . esc_attr( (string) wp_json_encode( (object) $a['options'] ) ) . '">' . esc_html( $a['label'] ) . '</button>';
		}
		return '<div class="zjob-mc" data-mount="marketing-card">' . ( '' !== $html ? '<div class="zprj-actions">' . $html . '</div>' : '' )
			. '<button type="button" class="zjob-mc-line" data-mc-line hidden></button><p class="zjob-mc-msg" role="status" aria-live="polite"></p></div>';
	}
}
