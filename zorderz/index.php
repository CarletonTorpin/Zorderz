<?php
/**
 * Zorderz Theme - Fallback Template
 *
 * The SPA lives in front-page.php. A logged-in user should never see
 * index.php — if they land here (post-OAuth bounce, stale bookmark,
 * WordPress Reading Settings edge case), serve front-page.php directly
 * instead of showing a dead end.
 *
 * @package Zorderz
 */

if ( is_user_logged_in() && file_exists( get_theme_file_path( 'front-page.php' ) ) ) {
	include get_theme_file_path( 'front-page.php' );
	exit;
}

// Not signed in: a page the business shows to visitors (ZDZ_Visitor_Door).
if ( class_exists( 'ZDZ_Visitor_Door' ) && ZDZ_Visitor_Door::opens() ) {
	include get_theme_file_path( 'public-page.php' );
	exit;
}

// Anything else: the sign-in gate in functions.php answers a browser before this. A program that asks for JSON
// comes here and is told no more than this.
get_header();
?>
<div style="padding: 2rem; text-align: center;">
    <h1><?php esc_html_e( 'Zorderz', 'zorderz' ); ?></h1>
    <p><?php esc_html_e( 'Please log in to continue.', 'zorderz' ); ?></p>
</div>
<?php
get_footer();
