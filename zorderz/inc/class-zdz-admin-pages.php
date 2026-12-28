<?php
/**
 * ZDZ_Admin_Pages: what all of Zorderz' pages in wp-admin share, so that each of them can be read on a phone.
 *
 * A box is never wider than the page, and a table that does not fit is shown as a list: one block for each row, every
 * value under the name of its column. assets/js/admin-pages.js finds those tables, assets/css/admin-pages.css draws them.
 * A page has nothing to do for it but to give its table a head (thead).
 *
 * The script also keeps what somebody typed when a form is refused, and offers to put it back in the boxes.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Admin_Pages {

	/** How the page names of the theme and of its apps begin. */
	const PAGES = '/^(?:zorderz|zdz|zagr|zana|zaw|zcam|zcc|zch|zdh|zdp|zest|zg|zhr|zib|zic|zim|zjob|zkv|zl|zles|zmi|zml|znote|zprep|zqid|zrcpt|zro|zrp|zsch|zsm|zsp|zstock|zsv|zter)(?:$|[-_])/';

	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/** Is this one of our pages? By the name in ?page=, as WordPress registered it. */
	public static function is_ours( string $page ): bool {
		return 1 === preg_match( self::PAGES, $page );
	}

	public static function enqueue(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page is looked at; nothing is changed
		if ( ! self::is_ours( $page ) ) {
			return;
		}
		$ver = (string) wp_get_theme( get_template() )->get( 'Version' );
		wp_enqueue_style( 'zdz-admin-pages', get_template_directory_uri() . '/assets/css/admin-pages.css', array(), $ver );
		wp_enqueue_script( 'zdz-admin-pages', get_template_directory_uri() . '/assets/js/admin-pages.js', array(), $ver, true );
		wp_localize_script( 'zdz-admin-pages', 'zdzAdminPages', array(
			'kept' => __( 'Not everything was taken. What you typed is not lost.', 'zorderz' ),
			'back' => __( 'Put it back in the boxes', 'zorderz' ),
		) );
	}
}

ZDZ_Admin_Pages::init();
