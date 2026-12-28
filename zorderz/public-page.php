<?php
/**
 * A page of the business's own website, as a visitor reads it: index.php and page-legal.php show it to whoever is not
 * signed in, where the business shows its pages (ZDZ_Visitor_Door::opens()).
 *
 * Plain on purpose: the business's name or logo, the page, and the way to the app's sign-in. Nothing of the app is loaded.
 * A site that wants another look puts its own template in a child theme (page.php, single.php, archive.php) or uses a page
 * builder; WordPress takes those first.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The app's scripts and styles stay behind; the design's own colours and the blocks' styles are kept.
add_action(
	'wp_enqueue_scripts',
	static function () {
		$ours = array( get_template_directory_uri() . '/' );
		if ( defined( 'ZDZ_APPS_URL' ) ) {
			$ours[] = (string) ZDZ_APPS_URL;
		}
		foreach ( array( wp_styles(), wp_scripts() ) as $queue ) {
			foreach ( $queue->queue as $handle ) {
				$src = isset( $queue->registered[ $handle ] ) ? (string) $queue->registered[ $handle ]->src : '';
				foreach ( $ours as $url ) {
					if ( '' !== $url && 0 === strpos( $src, $url ) && ! in_array( $handle, array( 'zdz-fonts', 'zdz-style' ), true ) ) {
						$queue->dequeue( $handle );
					}
				}
			}
		}
		wp_enqueue_style( 'wp-block-library' );
		wp_enqueue_global_styles();
	},
	PHP_INT_MAX
);

$zdz_name = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' );
$zdz_logo = class_exists( 'ZDZ_Business_Profile' ) ? (string) ( ZDZ_Business_Profile::logo( 'wide', 'light' )['url'] ?? '' ) : '';
?><!DOCTYPE html>
<html <?php language_attributes(); ?> data-theme="light">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
	<style>
		body{margin:0;background:var(--sys-bg);color:var(--sys-text);font-family:'Inter',system-ui,-apple-system,sans-serif;font-size:17px;line-height:1.65;overflow:auto;height:auto}
		.zdz-pub-top,.zdz-pub-foot{max-width:760px;margin:0 auto;padding:20px;display:flex;align-items:center;gap:12px;font-weight:600}
		.zdz-pub-top img{display:block;max-width:180px;max-height:56px;width:auto;height:auto}
		.zdz-pub{box-sizing:border-box;max-width:760px;margin:0 auto;padding:24px 20px;background:var(--sys-surface);border:1px solid var(--sys-border);border-radius:16px;overflow-wrap:break-word}
		.zdz-pub h1{font-size:28px;line-height:1.25;margin:0 0 16px}.zdz-pub h2{font-size:21px;line-height:1.3;margin:28px 0 8px}
		.zdz-pub img,.zdz-pub video,.zdz-pub iframe{max-width:100%;height:auto}.zdz-pub table{display:block;overflow-x:auto}
		.zdz-pub a,.zdz-pub-foot a{color:var(--sys-brand);text-decoration:underline}
		.zdz-pub-date{color:var(--sys-text-sec);font-size:15px;margin:0 0 8px}
		.zdz-pub-foot{font-weight:400;font-size:15px;color:var(--sys-text-sec);justify-content:space-between}
		@media(max-width:800px){.zdz-pub{border-radius:0;border-width:1px 0}}
	</style>
</head>
<body <?php body_class( 'zdz-public' ); ?>>
<?php wp_body_open(); ?>
<header class="zdz-pub-top">
	<?php if ( '' !== $zdz_logo ) : ?>
		<img src="<?php echo esc_url( $zdz_logo ); ?>" alt="<?php echo esc_attr( $zdz_name ); ?>">
	<?php else : ?>
		<?php echo esc_html( $zdz_name ); ?>
	<?php endif; ?>
</header>
<main class="zdz-pub">
	<?php if ( is_singular() ) : ?>
		<?php while ( have_posts() ) : ?>
			<?php the_post(); ?>
			<h1><?php the_title(); ?></h1>
			<?php if ( is_single() ) : ?>
				<p class="zdz-pub-date"><?php echo esc_html( get_the_date() ); ?></p>
			<?php endif; ?>
			<?php the_content(); ?>
			<?php wp_link_pages(); ?>
		<?php endwhile; ?>
	<?php else : ?>
		<h1><?php echo is_search() ? esc_html__( 'Search', 'zorderz' ) : ( is_home() ? esc_html( single_post_title( '', false ) ) : wp_kses_post( get_the_archive_title() ) ); ?></h1>
		<?php while ( have_posts() ) : ?>
			<?php the_post(); ?>
			<h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
			<p class="zdz-pub-date"><?php echo esc_html( get_the_date() ); ?></p>
			<?php the_excerpt(); ?>
		<?php endwhile; ?>
		<?php the_posts_navigation(); ?>
	<?php endif; ?>
</main>
<footer class="zdz-pub-foot">
	<span><?php echo esc_html( $zdz_name ); ?></span>
	<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Sign in', 'zorderz' ); ?></a>
</footer>
<?php wp_footer(); ?>
</body>
</html>
