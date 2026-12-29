<?php
/**
 * ZLES_Widget_App — the Lessons card (implements the theme's Widget_App_Interface).
 *
 * Someone with a lessons page: one button that opens it in a new tab. The admin tier: their own button if they have a
 * page, then every page that is set, by name, and where to set them. Anyone else is not given the app by itself
 * (zles_extra_allowed_apps()); when an administrator gave it to them by hand, the card says that no page is set.
 * Required only from inside after_setup_theme.
 *
 * @package Zorderz\Lessons
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZLES_Widget_App implements \Zorderz\Widget_App_Interface {

	/** The card's plain links: the theme shows a link in the text's own colour. */
	const LINK = 'display:inline-flex;align-items:center;min-height:44px;color:var(--sys-brand,LinkText);text-decoration:underline;text-underline-offset:3px';

	public function get_config(): array {
		return array(
			'id'          => ZLES_APP_ID,
			'nm'          => __( 'Lessons', 'zorderz' ),
			'icon'        => 'graduation-cap',
			'cat'         => 'team',
			'cc'          => '#56B4E9', // the Team group's colour; the group decides what is drawn
			'desc'        => __( 'Your own training page.', 'zorderz' ),
			'roles'       => ZLES_Pages::ROLES, // never the shared device
			'bridge_type' => 'inline_widget',
			'admin_url'   => admin_url( 'admin.php?page=' . ZLES_Admin::SLUG ),
			'classes'     => array( 'ZLES_Widget_App', 'ZLES_Pages', 'ZLES_Admin' ),
		);
	}

	public function render_mobile_view( int $user_id ): void {
		echo (string) $this->render_dashboard_widget( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts below
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		if ( ZLES_Pages::excluded( $user_id ) ) {
			return null;
		}
		$mine = ZLES_Pages::url_for( $user_id );
		$note = function ( $html, $more = '' ) {
			return '<p class="zles-note" style="margin:0;font-size:16px;line-height:1.4;color:var(--sys-text-sec);' . $more . '">' . $html . '</p>';
		};
		$html = '';
		if ( '' !== $mine ) {
			$html .= '<a class="zdz-btn zdz-btn--primary zles-open" href="' . esc_url( $mine, array( 'https' ) ) . '" target="_blank" rel="noopener noreferrer"'
				. ' style="display:flex;align-items:center;justify-content:center;min-height:48px;font-size:17px;text-decoration:none">' . esc_html__( 'Open my lessons', 'zorderz' ) . '</a>';
			$html .= $note( esc_html__( 'Your training page opens in a new tab. It may ask for a password of its own.', 'zorderz' ) );
		}
		if ( '' === $mine && ! ZLES_Pages::is_admin( $user_id ) ) {   // the app was given to them by hand, and no page is set: its tile must not do nothing
			$html .= $note( esc_html__( 'No lessons page is set for you yet. An administrator sets it under Zorderz, Lessons pages.', 'zorderz' ) );
		}
		if ( ZLES_Pages::is_admin( $user_id ) ) {
			$html .= $this->pages_set( $note, '' === $mine );
			if ( user_can( $user_id, 'manage_options' ) ) {
				$html .= $note( '<a href="' . esc_url( admin_url( 'admin.php?page=' . ZLES_Admin::SLUG ) ) . '" style="' . self::LINK . '">' . esc_html__( 'Set lessons pages', 'zorderz' ) . '</a>' );
			}
		}
		return '<div class="zles" id="zles" style="display:flex;flex-direction:column;gap:12px;padding:12px 16px 16px">' . $html . '</div>';
	}

	/** For the admin tier: whose pages are set. */
	private function pages_set( callable $note, bool $say_none ): string {
		$all = ZLES_Pages::all_set();
		if ( ! $all ) {
			return $say_none ? $note( esc_html__( 'No lessons page is set for anyone yet.', 'zorderz' ) ) : '';
		}
		$html = $note( esc_html__( 'Lessons pages set', 'zorderz' ), 'font-weight:600;' ) . '<ul class="zles-list" style="margin:0;padding:0;list-style:none">';
		foreach ( $all as $row ) {
			$html .= '<li style="font-size:16px"><a href="' . esc_url( $row['url'], array( 'https' ) ) . '" target="_blank" rel="noopener noreferrer" style="' . self::LINK . '">' . esc_html( $row['name'] ) . '</a></li>';
		}
		return $html . '</ul>';
	}
}
