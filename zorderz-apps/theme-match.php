<?php
/**
 * The apps and the theme are of one release. An update is two uploads, so for a moment, or for as long as nobody notices,
 * one of the two is older. This file speaks up when it is the theme:
 *
 *   - an administrator reads in wp-admin which file to upload;
 *   - while the theme is older than these apps can run beside (ZDZ_APPS_OLDEST_THEME), the apps wait: none of them starts.
 *     They would ask that theme for things it does not have, and stop in the middle: a sign-in too, so that nobody could
 *     come in to finish the update. WordPress, wp-admin, and signing in go on; the home page says what is missing, whoever
 *     asks for an app's page or data is told to come back (503), and the background work keeps its place in the queue.
 *     Beside any other older theme everything opens, and what is new in both halves waits for the theme;
 *   - while the active theme is not Zorderz' at all, they wait in the same way. The roles, the senders, and the addresses of
 *     their data are the theme's: without it the home page stopped with an error for everybody who is signed in, and a notice
 *     went out as sent that nobody had got. WordPress changes to another theme by itself when the active one's folder is missing.
 *
 * The other way round, older apps under a newer theme, is the theme's own notice (ZDZ_Apps_AutoInstall): they keep working.
 *
 * @package Zorderz\Apps
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The oldest theme these apps run beside. It goes up when an app uses, without asking first, what a newer theme brought. */
const ZDZ_APPS_OLDEST_THEME = '2.2.0';

/** The version of the Zorderz theme that is running, or '' when there is none. */
function zdz_apps_theme_version(): string {
	return class_exists( 'ZDZ_Plugin_API' ) && defined( 'ZDZ_THEME_VER_FLOOR' ) ? (string) ZDZ_THEME_VER_FLOOR : '';
}

/**
 * How the theme stands beside the apps: '' they match (or there is no theme to compare), 'older' behind, and the apps run
 * beside it, 'too_old' behind $oldest, which the apps cannot run beside.
 */
function zdz_apps_theme_behind( string $theme, string $apps, string $oldest = ZDZ_APPS_OLDEST_THEME ): string {
	if ( '' === $theme || ! version_compare( $theme, $apps, '<' ) ) {
		return '';
	}
	return version_compare( $theme, $oldest, '<' ) ? 'too_old' : 'older';
}

/**
 * The folder of the active theme when it is Zorderz', or '': known before the theme loads. A host can keep themes in more than
 * one folder. WordPress looks there itself only after the plugins have loaded, so here each of them is looked at.
 */
function zdz_apps_theme_dir(): string {
	$name = get_template();
	$dirs = array( get_template_directory() );
	foreach ( array_merge( array( get_option( 'template_root' ), '/themes' ), (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) ) as $root ) {
		$root = is_string( $root ) ? rtrim( $root, '/\\' ) : '';
		if ( '' !== $root && '' !== $name ) {
			$dirs[] = $root . '/' . $name;
			$dirs[] = WP_CONTENT_DIR . $root . '/' . $name;   // WordPress writes it either way
		}
	}
	foreach ( $dirs as $dir ) {
		if ( is_file( $dir . '/inc/class-zdz-plugin-api.php' ) && is_readable( $dir . '/style.css' ) ) {
			return $dir;
		}
	}
	return '';
}

/** Is the active theme another one than Zorderz', or its folder not there? */
function zdz_apps_other_theme(): bool {
	return '' === zdz_apps_theme_dir();
}

/**
 * Do the apps have to wait for the theme, or for a newer one? Asked before the first of them loads, when the theme has not loaded
 * either: its version is read from its style.css. If so, whoever asks for one of them hears it in this request.
 */
function zdz_apps_wait_for_theme(): bool {
	$dir   = zdz_apps_theme_dir();
	$other = '' === $dir;
	if ( ! $other && 'too_old' !== zdz_apps_theme_behind( (string) get_file_data( $dir . '/style.css', array( 'version' => 'Version' ) )['version'], ZDZ_APPS_VERSION ) ) {
		return false;
	}
	// The addresses of the apps' own pages (a customer's link) are kept, also when WordPress writes its list of them anew
	// meanwhile, as it does after a change of theme.
	$kept = get_option( 'rewrite_rules' );
	add_filter(
		'rewrite_rules_array',
		static function ( $rules ) use ( $kept ) {
			$own = array_filter( is_array( $kept ) ? $kept : array(), static function ( $to ) {
				parse_str( (string) wp_parse_url( (string) $to, PHP_URL_QUERY ), $asks );
				return (bool) zdz_apps_asked( $asks );
			} );
			return $own + (array) $rules;
		}
	);
	// Background work: what is due stays due. Without the apps nobody would do it, and WordPress would take it off the list.
	add_filter(
		'pre_get_ready_cron_jobs',
		static function () {
			$due = array();
			foreach ( _get_cron_array() as $at => $hooks ) {
				$others = $at > microtime( true ) ? array() : array_filter( $hooks, static function ( $hook ) { return ! zdz_apps_own_name( (string) $hook ); }, ARRAY_FILTER_USE_KEY );
				if ( $others ) {
					$due[ $at ] = $others;
				}
			}
			return $due;
		}
	);
	// An app's own page, its data, and its buttons. The rules that lead to an app's page (a customer's link) are still kept, but
	// nobody knows what they ask for: without this, WordPress would answer with the home page, which asks a visitor to sign in.
	add_action(
		'template_redirect',
		static function () use ( $other ) {
			global $wp;
			$rule = array();
			parse_str( (string) ( $wp->matched_query ?? '' ), $rule );
			// beside another theme, a page that is not there may be any page of that website
			if ( ( ! $other && is_404() ) || zdz_apps_asked( array_diff_key( $rule + $_GET, array_flip( (array) ( $wp->public_query_vars ?? array() ) ) ) + array_intersect_key( $rule, array( 'post_type' => 1 ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only the names, and nothing is done
				zdz_apps_come_back();
			}
		},
		2   // after the theme's own addresses (its service worker), and before it asks a visitor to sign in
	);
	add_filter(
		'rest_post_dispatch',
		static function ( $answer, $server, $request ) {
			if ( $answer instanceof WP_REST_Response && 404 === $answer->get_status() && 1 === preg_match( '#^/(?:zorderz|zim)/#', $request->get_route() ) && 'rest_no_route' === ( $answer->get_data()['code'] ?? '' ) ) {
				$answer = new WP_REST_Response( array( 'code' => 'zdz_updating', 'message' => zdz_apps_come_back_words(), 'data' => array( 'status' => 503 ) ), 503, array( 'Retry-After' => '120' ) );
			}
			return $answer;
		},
		10,
		3
	);
	add_action(
		'admin_init',
		static function () {
			$do = wp_doing_ajax() && is_string( $_REQUEST['action'] ?? null ) ? sanitize_key( $_REQUEST['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nothing is done: only whether anybody answers this name
			if ( zdz_apps_own_name( $do ) && ! has_action( ( is_user_logged_in() ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . $do ) ) {
				zdz_apps_come_back();
			}
		},
		PHP_INT_MAX
	);
	// Turned off or on while they wait: what the apps would do themselves.
	register_deactivation_hook(
		ZDZ_APPS_FILE,
		static function () {
			foreach ( _get_cron_array() as $hooks ) {
				foreach ( array_keys( (array) $hooks ) as $hook ) {
					if ( 0 !== strpos( (string) $hook, 'zdz_' ) && zdz_apps_own_name( (string) $hook ) ) {
						wp_unschedule_hook( $hook );
					}
				}
			}
			flush_rewrite_rules();
		}
	);
	register_activation_hook(
		ZDZ_APPS_FILE,
		static function () {
			delete_option( 'zdz_apps_version' );   // so that the first request beside the newer theme does all of a first start
		}
	);
	return true;
}

function zdz_apps_own_name( string $name ): bool {
	return 1 === preg_match( '/^' . ZDZ_OWN_NAMES . '/', $name );
}

/** What in a request (names and values) asks for a page of an app; the theme's own names (zdz_) are not. */
function zdz_apps_asked( array $asks ): array {
	return array_filter(
		$asks,
		static function ( $value, $name ) {
			$name = 'post_type' === $name && is_string( $value ) ? $value : (string) $name;
			return 0 !== strpos( $name, 'zdz_' ) && zdz_apps_own_name( $name );
		},
		ARRAY_FILTER_USE_BOTH
	);
}

function zdz_apps_come_back_words(): string {
	return zdz_apps_other_theme()
		? __( 'This page is not available at the moment. Please try again later. Nothing is lost.', 'zorderz' )
		: __( 'Zorderz is being updated. Please try again in a few minutes. Nothing is lost.', 'zorderz' );
}

/** The answer to whoever asks for an app that waits. */
function zdz_apps_come_back(): void {
	nocache_headers();
	header( 'Retry-After: 120' );
	if ( wp_doing_ajax() ) {
		wp_send_json_error( array( 'code' => 'zdz_updating', 'message' => zdz_apps_come_back_words() ), 503 );
		return;
	}
	wp_die( esc_html( zdz_apps_come_back_words() ), zdz_apps_other_theme() ? esc_html__( 'Not available at the moment', 'zorderz' ) : esc_html__( 'The update is not finished', 'zorderz' ), array( 'response' => 503 ) );
}

/** Beside another theme the apps wait, which looks like an empty site and says nothing about why. This notice does. */
add_action(
	'admin_notices',
	function () {
		if ( class_exists( 'ZDZ_Plugin_API' ) || ! ( current_user_can( 'switch_themes' ) || current_user_can( 'install_themes' ) ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p>',
			esc_html__( 'Zorderz Apps needs the Zorderz theme to be active.', 'zorderz' ),
			esc_html__( 'The theme brings the home page, the roles, and the stored pictures that the apps work with. Until it is active the apps wait: none of them opens, no reminder or email of theirs goes out, and nothing is lost.', 'zorderz' ),
			esc_url( admin_url( 'themes.php' ) ),
			esc_html__( 'Switch it on', 'zorderz' )
		);
		$door = get_option( 'zdz_file_door', array() );
		if ( is_array( $door ) && ! empty( $door['on'] ) ) {
			// The rule for stored files (the theme's ZDZ_File_Rule) in nginx or in a host's panel: only its owner can take it out.
			echo '<p>' . esc_html__( 'Your server still sends the addresses of stored files to Zorderz, and without the theme nobody answers there: pictures of your website are missing. Take that rule out where it was put in (nginx, or your host\'s panel), or switch the Zorderz theme on again.', 'zorderz' ) . '</p>';
		}
		echo '</div>';
	}
);

add_action(
	'admin_notices',
	function () {
		$theme  = zdz_apps_theme_version();
		$behind = zdz_apps_theme_behind( $theme, ZDZ_APPS_VERSION );
		if ( '' === $behind || ! current_user_can( 'install_themes' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'The Zorderz update is not finished.', 'zorderz' ),
			esc_html( sprintf(
				'too_old' === $behind
					/* translators: 1: the apps' version, 2: the theme's version, 3: a file name */
					? __( 'The apps are %1$s and the theme is still %2$s. Upload %3$s too. Until then the apps wait, and people cannot open the home page.', 'zorderz' )
					/* translators: 1: the apps' version, 2: the theme's version, 3: a file name */
					: __( 'The apps are %1$s and the theme is still %2$s. Upload %3$s too. Everything opens meanwhile; what is new waits for it.', 'zorderz' ),
				ZDZ_APPS_VERSION,
				$theme,
				'zorderz-theme-' . ZDZ_APPS_VERSION . '.zip'
			) ),
			esc_url( admin_url( 'theme-install.php?browse=popular&upload' ) ),
			esc_html__( 'Upload the theme', 'zorderz' )
		);
	}
);

add_action(
	'template_redirect',
	function () {
		if ( ! is_user_logged_in() || ! is_front_page() || 'too_old' !== zdz_apps_theme_behind( zdz_apps_theme_version(), ZDZ_APPS_VERSION ) ) {
			return;
		}
		$admin = current_user_can( 'install_themes' );
		nocache_headers();
		header( 'Retry-After: 120' );
		wp_die(
			$admin
				/* translators: 1: a version number, 2: a version number, 3: a file name */
				? esc_html( sprintf( __( 'The apps are %1$s and the theme is still %2$s. Upload %3$s under Appearance, Themes, and this page opens again. Nothing is lost.', 'zorderz' ), ZDZ_APPS_VERSION, zdz_apps_theme_version(), 'zorderz-theme-' . ZDZ_APPS_VERSION . '.zip' ) )
				: esc_html( zdz_apps_come_back_words() ),
			esc_html__( 'The update is not finished', 'zorderz' ),
			array(
				'response'  => 503,
				'link_url'  => $admin ? esc_url( admin_url( 'theme-install.php?browse=popular&upload' ) ) : '',
				'link_text' => $admin ? esc_html__( 'Upload the theme', 'zorderz' ) : '',
			)
		);
	},
	0
);
